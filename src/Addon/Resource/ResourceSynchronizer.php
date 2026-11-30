<?php

declare(strict_types=1);

namespace PTAdmin\Addon\Resource;

use Illuminate\Database\ConnectionInterface;
use PTAdmin\Admin\Navigation\MenuSynchronizer;
use PTAdmin\Addon\Exception\AddonException;
use PTAdmin\Addon\Frontend\FrontendRegistry;
use PTAdmin\Addon\Manifest\ManifestVerifier;
use PTAdmin\Addon\Runtime\AddonAutoloader;
use PTAdmin\Addon\Runtime\RuntimeRegistrar;
use PTAdmin\Core\Config\ConfigService;
use PTAdmin\Core\Config\Models\ConfigDefinition;
use PTAdmin\Core\Dictionary\DictionarySynchronizer;
use PTAdmin\Notice\NoticeSynchronizer;
use PTAdmin\Schema\Contracts\ResourceServiceInterface;
use PTAdmin\Schema\Meta\Models\Resource;
use PTAdmin\Schema\SchemaFile\SchemaFileSynchronizer;
use PTAdmin\Schema\SchemaFile\SchemaPublishGuidance;
use PTAdmin\Schema\SchemaFile\SchemaSourceDiscovery;

/**
 * 先发布含 DDL 的 Schema，再在独立事务内同步配置、字典与后台资源。
 *
 * 插件升级后不再声明的资源会被停用而不是删除，保证已有配置值和业务表数据可在重新启用或回滚后继续使用。
 */
final class ResourceSynchronizer implements ResourceSynchronizerInterface
{
    public function __construct(
        private ResourceServiceInterface $resources,
        private ConfigService $configs,
        private ConnectionInterface $database,
        private SchemaSourceDiscovery $schemaSources,
        private SchemaFileSynchronizer $schemaSynchronizer,
        private MenuSynchronizer $menus,
        private DictionarySynchronizer $dictionaries,
        private NoticeSynchronizer $notices,
        private FrontendRegistry $frontend,
        private RuntimeRegistrar $runtime,
        private ?AddonAutoloader $autoloader = null,
        private ?ManifestVerifier $manifestVerifier = null,
    ) {
    }

    /**
     * 以插件 code 作为稳定 Owner 同步全部资源，并拒绝需要显式危险发布确认的 Schema 变更。
     *
     * @return array{schemas:int,configs:int,dicts:int,notices:int,admin_menus:int,admin_resources:int}
     */
    public function sync(string $directory, string $code): array
    {
        $manifest = ($this->manifestVerifier ??= new ManifestVerifier())->verifyRuntime($directory);
        ($this->autoloader ??= new AddonAutoloader())->register($directory, $manifest);
        $this->runtime->prepareServices($directory, $manifest);
        return $this->frontend->withAddonDesignFlows($directory, $manifest, function () use ($directory, $code): array {
            $counts = ['schemas' => 0, 'configs' => 0, 'dicts' => 0, 'notices' => 0, 'admin_menus' => 0, 'admin_resources' => 0];
            $ownerCode = strtolower($code);
            $schemaKeys = [];
            $configKeys = [];
            $schemaFiles = $this->schemaSources->discoverDirectory(
                $directory.'/database/schemas',
                'addon',
                $ownerCode,
                'addon:'.$code
            );
            $results = $this->schemaSynchronizer->sync($schemaFiles, false, false);
            $blocked = array_values(array_filter($results, static fn (array $result): bool => $result['status'] === 'blocked'));
            if ($blocked !== []) {
                $guidance = SchemaPublishGuidance::blocked($blocked, '插件 '.$code);
                throw new AddonException(
                    '插件 '.$code.'：'.$guidance->getMessage(),
                    'schema_publish_blocked',
                    ['resource_key' => $blocked[0]['resource'], 'risk' => $blocked[0]['risk']] + $guidance->details
                );
            }
            foreach ($results as $result) {
                $schemaKey = $result['resource'];
                $storedResource = Resource::query()->where('resource_key', $schemaKey)->first();
                if ($storedResource?->status === 'disabled') {
                    $this->resources->enableResource($schemaKey);
                }
                $schemaKeys[] = $schemaKey;
                $counts['schemas']++;
            }
            $presetFiles = $this->schemaSources->discoverDirectory(
                $directory.'/database/schema-presets',
                'addon',
                $ownerCode,
                'addon:'.$code
            );
            $counts['schemas'] += $this->schemaSynchronizer->syncCustomPresets($presetFiles);
            // Schema 发布自行维护元数据事务；DDL 必须在其余资源的事务之外执行。
            return $this->database->transaction(function () use ($directory, $code, $ownerCode, $schemaKeys, $configKeys, $counts): array {
                foreach ($this->jsonFiles($directory.'/resources', 'config.') as $path) {
                    $definitions = $this->objectOrList($path);
                    foreach ($definitions as $definition) {
                        $definition['owner_type'] = 'addon';
                        $definition['owner_code'] = $ownerCode;
                        $this->configs->syncDefinition($definition);
                        $configKeys[] = (string) ($definition['config_key'] ?? '');
                        $counts['configs']++;
                    }
                }
                $menuResult = $this->menus->syncAddon($directory, $code);
                $counts['admin_menus'] = count($menuResult['menu_keys']);
                $counts['admin_resources'] = count($menuResult['resource_keys']);
                $counts['dicts'] = $this->dictionaries->syncAddon($directory, $ownerCode);
                $counts['notices'] = $this->notices->syncAddon($directory, $ownerCode);
                $schemaQuery = Resource::query()->where(['owner_type' => 'addon', 'owner_code' => $ownerCode]);
                if ($schemaKeys !== []) {
                    $schemaQuery->whereNotIn('resource_key', $schemaKeys);
                }
                $schemaQuery->where('source_type', 'code');
                foreach ($schemaQuery->get() as $resource) {
                    $this->resources->disableResource((string) $resource->resource_key);
                }

                $configQuery = ConfigDefinition::query()->where(['owner_type' => 'addon', 'owner_code' => $ownerCode]);
                if ($configKeys !== []) {
                    $configQuery->whereNotIn('config_key', $configKeys);
                }
                $configQuery->update(['status' => false]);

                return $counts;
            });
        });
    }

    /** 停用插件的资源定义和菜单可见性，不删除配置值、Schema 版本或业务数据。 */
    public function deactivate(string $code): void
    {
        $ownerCode = strtolower($code);
        $this->database->transaction(function () use ($ownerCode): void {
            foreach (Resource::query()->where(['owner_type' => 'addon', 'owner_code' => $ownerCode])->where('source_type', 'code')->get() as $resource) {
                $this->resources->disableResource((string) $resource->resource_key);
            }
            $this->menus->deactivateAddon($ownerCode);
            $this->dictionaries->deactivate('plugin', $ownerCode);
            $this->notices->deactivate('addon', $ownerCode);
        });
    }

    /** @return array<int, string> */
    private function jsonFiles(string $directory, string $prefix): array
    {
        if (!is_dir($directory)) {
            return [];
        }
        $paths = glob($directory.'/'.$prefix.'*.json') ?: [];
        sort($paths, SORT_STRING);
        return $paths;
    }

    /** @return array<int, array<string, mixed>> */
    private function objectOrList(string $path): array
    {
        $decoded = json_decode((string) file_get_contents($path), true);
        if (!is_array($decoded)) {
            throw new AddonException('Addon resource JSON is invalid.', 'invalid_resource_definition', ['path' => $path]);
        }
        $items = array_is_list($decoded) ? $decoded : [$decoded];
        foreach ($items as $item) {
            if (!is_array($item) || array_is_list($item)) {
                throw new AddonException('Addon resource definition must be an object.', 'invalid_resource_definition', ['path' => $path]);
            }
        }
        return $items;
    }
}
