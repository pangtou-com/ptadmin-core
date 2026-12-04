<?php

declare(strict_types=1);

namespace PTAdmin\Core\Config;

use PTAdmin\Core\Config\Models\ConfigDefinition;
use PTAdmin\Core\Config\Models\ConfigValue;
use PTAdmin\Schema\Definition\Schema;
use PTAdmin\Schema\Support\FieldProtection;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Arr;
use Throwable;

/**
 * 配置定义和值的统一服务。值按 global 作用域保存为一条 JSON 对象记录。
 */
final class ConfigService
{
    public function __construct(private ConfigValueCodec $codec)
    {
    }

    /** 通过配置组与字段路径读取生效值，默认读取 Core 配置，例如 site.url。 */
    public function value(string $path, string $ownerType = 'core', string $ownerCode = 'ptadmin'): mixed
    {
        $segments = explode('.', $path, 2);
        if (count($segments) !== 2 || $segments[0] === '' || $segments[1] === '') {
            throw new ConfigException('Configuration path must contain a group and field: '.$path, 'config_path_invalid');
        }
        $configuration = $this->get($ownerType, $ownerCode, $segments[0]);

        return Arr::get($configuration['effective_values'], $segments[1]);
    }

    /** 服务端专用：读取并解密指定凭据，不暴露给配置 HTTP 接口。 */
    public function secretValue(string $path, string $ownerType = 'core', string $ownerCode = 'ptadmin'): ?string
    {
        $segments = explode('.', $path, 2);
        if (count($segments) !== 2 || $segments[0] === '' || $segments[1] === '') {
            throw new ConfigException('Configuration path must contain a group and field: '.$path, 'config_path_invalid');
        }
        $definition = $this->definition($ownerType, $ownerCode, $segments[0]);
        foreach ((array) ($definition->schema_json['fields'] ?? []) as $field) {
            if ($field['name'] !== $segments[1]) {
                continue;
            }
            if (FieldProtection::mode($field) !== 'encrypted') {
                throw new ConfigException('Configuration field is not encrypted: '.$path, 'config_secret_invalid');
            }
            $value = ConfigValue::query()->where([
                'owner_type' => $ownerType, 'owner_code' => $ownerCode, 'config_key' => $segments[0],
                'scope_type' => 'global', 'scope_id' => '',
            ])->first();
            return FieldProtection::reveal($value?->value_json[$segments[1]] ?? null, $field);
        }
        throw new ConfigException('Configuration secret field was not found: '.$path, 'config_secret_invalid');
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function syncDefinition(array $input): array
    {
        $key = trim((string) ($input['config_key'] ?? ''));
        return $this->syncDefinitions(trim((string) ($input['owner_type'] ?? '')), trim((string) ($input['owner_code'] ?? '')), [$input])[$key];
    }

    /** 同一来源的配置共享行锁和历史值检查。重复声明按文件顺序生效。 */
    public function syncDefinitions(string $ownerType, string $ownerCode, array $inputs): array
    {
        return DB::transaction(function () use ($ownerType, $ownerCode, $inputs): array {
            $owner = ['owner_type' => $ownerType, 'owner_code' => $ownerCode];
            $result = [];
            foreach (array_chunk($inputs, 100) as $batch) {
                $keys = array_map(static fn ($input) => trim((string) ($input['config_key'] ?? '')), $batch);
                $query = ConfigDefinition::query()->where($owner)->whereIn('config_key', $keys);
                $stored = (clone $query)->orderBy('config_key')->lockForUpdate()->get()->keyBy('config_key');
                $models = $stored->all();
                $protected = [];
                foreach ($batch as $index => $input) {
                    $key = $keys[$index];
                    $definition = $models[$key] ?? new ConfigDefinition($owner + ['config_key' => $key]);
                    $attributes = $this->definitionAttributes($input, $ownerType, $ownerCode, $key);
                    if (isset($models[$key])) {
                        $previous = array_column($definition->schema_json['fields'], null, 'name');
                        foreach ($attributes['schema_json']['fields'] as $field) {
                            $before = FieldProtection::mode($previous[$field['name']] ?? []);
                            $after = FieldProtection::mode($field);
                            if ($before !== $after && in_array('encrypted', [$before, $after], true)) {
                                $protected[$key][$field['name']] = true;
                            }
                        }
                    }
                    $models[$key] = $definition->fill($attributes);
                }
                if ($protected !== []) {
                    $values = ConfigValue::query()->where($owner)->whereIn('config_key', array_keys($protected))
                        ->select(['id', 'config_key', 'value_json'])->lazyById(250);
                    foreach ($values as $value) {
                        foreach ($protected[$value->config_key] as $name => $_) {
                            if (array_key_exists($name, (array) $value->value_json)) {
                                throw new ConfigException('Configuration secret storage changes require a data migration: '.$value->config_key.'.'.$name, 'config_secret_migration_required');
                            }
                        }
                    }
                }
                $writes = [];
                $changedKeys = [];
                foreach ($models as $key => $model) {
                    if (!$model->exists || $model->isDirty()) {
                        $changedKeys[] = $key;
                        $attributes = $model->getAttributes();
                        unset($attributes['id'], $attributes['created_at'], $attributes['updated_at']);
                        $writes[$model->exists ? 'update' : 'insert'][] = $attributes + ['created_at' => now(), 'updated_at' => now()];
                    }
                }
                foreach ($writes as $action => $rows) {
                    foreach (array_chunk($rows, 50) as $chunk) {
                        if ($action === 'insert') {
                            ConfigDefinition::query()->insert($chunk);
                        } else {
                            ConfigDefinition::query()->upsert($chunk, ['owner_type', 'owner_code', 'config_key'],
                                array_values(array_diff(array_keys($chunk[0]), ['owner_type', 'owner_code', 'config_key', 'created_at'])));
                        }
                    }
                }
                $this->invalidateDefinitionsAfterCommit($ownerType, $ownerCode, $changedKeys);
                if (isset($writes['insert'])) {
                    $models = $query->get()->keyBy('config_key')->all();
                }
                foreach ($models as $key => $model) {
                    $result[$key] = $this->definitionPayload($model);
                }
            }
            return $result;
        });
    }

    private function definitionAttributes(array $input, string $ownerType, string $ownerCode, string $configKey): array
    {
        $groupCode = trim((string) ($input['group_code'] ?? ''));
        $title = trim((string) ($input['title'] ?? ''));
        $icon = (string) ($input['icon'] ?? 'general');
        $exposure = (string) ($input['exposure'] ?? 'internal');
        $activationMode = (string) ($input['activation_mode'] ?? 'immediate');
        if (!in_array($ownerType, ['core', 'addon', 'app'], true)) {
            throw new ConfigException('Configuration owner type is invalid.', 'config_owner_invalid');
        }
        if ($ownerCode === '' || preg_match('/^[a-z][a-z0-9_.-]{0,127}$/', $ownerCode) !== 1) {
            throw new ConfigException('Configuration owner code is invalid.', 'config_owner_invalid');
        }
        if ($configKey === '' || preg_match('/^[a-z][a-z0-9_.-]{0,190}$/', $configKey) !== 1) {
            throw new ConfigException('Configuration key is invalid.', 'config_key_invalid');
        }
        try {
            ConfigGroups::assert($groupCode);
        } catch (Throwable $exception) {
            throw new ConfigException($exception->getMessage(), 'config_group_invalid');
        }
        if ($title === '') {
            throw new ConfigException('Configuration title is required.', 'config_definition_invalid');
        }
        if (!in_array($icon, ['general', 'security', 'resource', 'notification', 'custom'], true)) {
            throw new ConfigException('Configuration icon is invalid.', 'config_definition_invalid');
        }
        if (!in_array($exposure, ['internal', 'public'], true)) {
            throw new ConfigException('Configuration exposure is invalid.', 'config_definition_invalid');
        }
        if (!in_array($activationMode, ['immediate', 'page_reload'], true)) {
            throw new ConfigException('Configuration activation mode is invalid.', 'config_definition_invalid');
        }

        $schemaData = (array) ($input['schema'] ?? []);
        $schemaData['name'] = self::schemaName($configKey, $schemaData['name'] ?? null);
        $schemaData['title'] = (string) ($schemaData['title'] ?? $title);
        if (!in_array(data_get($schemaData, 'extensions.ptadmin.configuration.management', 'generic'), ['generic', 'dedicated'], true)) {
            throw new ConfigException('Configuration management must be generic or dedicated.', 'config_definition_invalid');
        }
        $schema = new Schema($schemaData);
        $issues = $schema->validate();
        if ($issues !== []) {
            throw new ConfigException($issues[0]['message'], 'config_schema_invalid', ['issues' => $issues]);
        }
        return [
            'group_code' => $groupCode,
            'title' => $title,
            'description' => (string) ($input['description'] ?? ''),
            'icon' => $icon,
            'exposure' => $exposure,
            'activation_mode' => $activationMode,
            'schema_json' => $schema->toArray(),
            'checksum' => $schema->checksum(),
            'status' => array_key_exists('status', $input) ? (bool) $input['status'] : true,
        ];
    }

    /** @return array<int, array<string, mixed>> */
    public function definitions(array $filters = [], bool $includeDedicated = true): array
    {
        $query = ConfigDefinition::query()->where('status', true)->orderBy('group_code')->orderBy('id');
        foreach (['owner_type', 'owner_code', 'group_code', 'config_key'] as $field) {
            $value = trim((string) ($filters[$field] ?? ''));
            if ($value !== '') {
                $query->where($field, $value);
            }
        }

        if (!$includeDedicated) {
            $path = 'schema_json->extensions->ptadmin->configuration->management';
            $query->where(static fn ($builder) => $builder->whereNull($path)->orWhere($path, '!=', 'dedicated'));
        }
        return $query->get()
            ->map(fn (ConfigDefinition $definition): array => $this->definitionPayload($definition))->values()->all();
    }

    /** 通用 HTTP 配置入口不能绕过专用页面的业务校验与权限。 */
    public function assertGenericAccess(string $ownerType, string $ownerCode, string $configKey): void
    {
        $definition = $this->definition($ownerType, $ownerCode, $configKey);
        if (data_get($definition->schema_json, 'extensions.ptadmin.configuration.management') === 'dedicated') {
            throw new ConfigException('请在对应业务页面管理此配置。', 'config_dedicated_editor_required');
        }
    }

    /** 停用上次同步后移除的声明，同时失效已缓存的启用状态。 */
    public function deactivateMissingDefinitions(string $ownerType, string $ownerCode, array $declared): int
    {
        return DB::transaction(function () use ($ownerType, $ownerCode, $declared): int {
            $count = 0;
            ConfigDefinition::query()->where(['owner_type' => $ownerType, 'owner_code' => $ownerCode, 'status' => true])
                ->whereNotIn('config_key', $declared)->select(['id', 'config_key'])->lockForUpdate()
                ->chunkById(100, function ($definitions) use ($ownerType, $ownerCode, &$count): void {
                    $count += ConfigDefinition::query()->whereIntegerInRaw('id', $definitions->modelKeys())->update(['status' => false]);
                    $this->invalidateDefinitionsAfterCommit($ownerType, $ownerCode, $definitions->pluck('config_key')->all());
                });
            return $count;
        });
    }

    private function invalidateDefinitionsAfterCommit(string $ownerType, string $ownerCode, array $configKeys): void
    {
        if ($configKeys === []) {
            return;
        }
        $keys = [];
        foreach ($configKeys as $key) {
            $keys[] = $this->definitionCacheKey($ownerType, $ownerCode, $key);
            $keys[] = $this->valueCacheKey($ownerType, $ownerCode, $key, 'global', '');
        }
        DB::afterCommit(static function () use ($keys): void {
            $cache = Cache::store();
            if ($cache->getStore() instanceof DatabaseStore) {
                // remember 将 null 当作未命中。数据库缓存用一次批量写入失效整组旧值。
                $cache->putMany(array_fill_keys($keys, null), 1);
            } else {
                $cache->deleteMultiple($keys);
            }
        });
    }

    /** @return array<string, mixed> */
    public function deactivateDefinition(string $ownerType, string $ownerCode, string $configKey): array
    {
        $definition = ConfigDefinition::query()->where([
            'owner_type' => $ownerType,
            'owner_code' => $ownerCode,
            'config_key' => $configKey,
        ])->first();
        if (!$definition) {
            throw new ConfigException('Configuration definition was not found.', 'config_not_found');
        }
        $definition->status = false;
        $definition->save();
        $this->forgetAfterCommit($this->definitionCacheKey($ownerType, $ownerCode, $configKey));

        return $this->definitionPayload($definition);
    }

    /** @return array<string, mixed> */
    public function get(string $ownerType, string $ownerCode, string $configKey, string $scopeType = 'global', string $scopeId = ''): array
    {
        $this->assertScope($scopeType, $scopeId);
        $definition = $this->definition($ownerType, $ownerCode, $configKey);
        $valuePayload = $this->rememberOutsideTransaction(
            $this->valueCacheKey($ownerType, $ownerCode, $configKey, $scopeType, $scopeId),
            3600,
            static function () use ($ownerType, $ownerCode, $configKey, $scopeType, $scopeId): array {
                $value = ConfigValue::query()->where([
                    'owner_type' => $ownerType,
                    'owner_code' => $ownerCode,
                    'config_key' => $configKey,
                    'scope_type' => $scopeType,
                    'scope_id' => $scopeId,
                ])->first();
                // Laravel 把 null 当作缓存未命中；尚未保存的配置也要缓存其缺省状态。
                return $value?->toArray() ?? [];
            },
        );
        $stored = is_array($valuePayload) ? (array) ($valuePayload['value_json'] ?? []) : [];

        return [
            'definition' => $this->definitionPayload($definition),
            'scope' => ['type' => $scopeType, 'id' => $scopeId],
            'defaults' => $this->codec->decode((array) $definition->schema_json, []),
            'overrides' => $this->codec->decode((array) $definition->schema_json, $stored, false),
            'effective_values' => $this->codec->decode((array) $definition->schema_json, $stored),
            'revision' => is_array($valuePayload) ? (int) ($valuePayload['revision'] ?? 0) : 0,
            'updated_at' => is_array($valuePayload) && !empty($valuePayload['updated_at'])
                ? (int) strtotime((string) $valuePayload['updated_at'])
                : null,
            'checksum' => is_array($valuePayload) ? ($valuePayload['checksum'] ?? null) : null,
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function put(string $ownerType, string $ownerCode, string $configKey, array $data, string $scopeType = 'global', string $scopeId = '', ?int $expectedRevision = null): array
    {
        return DB::transaction(function () use ($ownerType, $ownerCode, $configKey, $data, $scopeType, $scopeId, $expectedRevision): array {
            $identity = ['owner_type' => $ownerType, 'owner_code' => $ownerCode, 'config_key' => $configKey];
            $definition = ConfigDefinition::query()->where($identity)->where('status', true)->lockForUpdate()->first();
            if ($definition === null) {
                throw new ConfigException('Configuration definition was not found.', 'config_not_found', $identity);
            }
            $this->assertScope($scopeType, $scopeId);
            $existing = ConfigValue::query()->where([
                'owner_type' => $ownerType,
                'owner_code' => $ownerCode,
                'config_key' => $configKey,
                'scope_type' => $scopeType,
                'scope_id' => $scopeId,
            ])->lockForUpdate()->first();
            $currentRevision = $existing ? (int) $existing->revision : 0;
            if ($expectedRevision !== null && $expectedRevision !== $currentRevision) {
                throw new ConfigException('Configuration value was changed by another request.', 'config_revision_conflict', [
                    'expected_revision' => $expectedRevision,
                    'actual_revision' => $currentRevision,
                ]);
            }
            try {
                $encoded = $this->codec->encodeOverrides(
                    (array) $definition->schema_json,
                    $data,
                    $existing ? (array) $existing->value_json : [],
                );
            } catch (Throwable $exception) {
                throw $exception instanceof ConfigException
                    ? $exception
                    : new ConfigException($exception->getMessage(), 'config_value_invalid');
            }
            $checksum = hash('sha256', json_encode($encoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $now = now();
            $value = $existing ?: new ConfigValue();
            $value->fill([
                'owner_type' => $ownerType,
                'owner_code' => $ownerCode,
                'config_key' => $configKey,
                'scope_type' => $scopeType,
                'scope_id' => $scopeId,
                'value_json' => $encoded,
                'checksum' => $checksum,
                'revision' => $currentRevision + 1,
                'updated_at' => $now,
            ]);
            if (!$value->exists) {
                $value->created_at = $now;
            }
            $value->save();
            $this->forgetAfterCommit($this->valueCacheKey($ownerType, $ownerCode, $configKey, $scopeType, $scopeId));

            return $this->get($ownerType, $ownerCode, $configKey, $scopeType, $scopeId);
        });
    }

    private function definition(string $ownerType, string $ownerCode, string $configKey): ConfigDefinition
    {
        $definition = $this->rememberOutsideTransaction($this->definitionCacheKey($ownerType, $ownerCode, $configKey), 3600, static function () use ($ownerType, $ownerCode, $configKey): ?ConfigDefinition {
            return ConfigDefinition::query()->where([
                'owner_type' => $ownerType,
                'owner_code' => $ownerCode,
                'config_key' => $configKey,
                'status' => true,
            ])->first();
        });
        if (!$definition) {
            throw new ConfigException('Configuration definition was not found.', 'config_not_found', [
                'owner_type' => $ownerType,
                'owner_code' => $ownerCode,
                'config_key' => $configKey,
            ]);
        }

        return $definition;
    }

    /** 事务中的配置不得写入共享缓存，避免回滚后仍读到未提交值。 */
    private function rememberOutsideTransaction(string $key, int $ttl, callable $load): mixed
    {
        return DB::connection()->transactionLevel() > 0 ? $load() : Cache::remember($key, $ttl, $load);
    }

    private function forgetAfterCommit(string $key): void
    {
        Cache::forget($key);
        if (DB::connection()->transactionLevel() > 0) {
            DB::afterCommit(static fn () => Cache::forget($key));
        }
    }

    private function definitionCacheKey(string $ownerType, string $ownerCode, string $configKey): string
    {
        return 'ptadmin:config:definition:'.$ownerType.':'.$ownerCode.':'.$configKey;
    }

    private function valueCacheKey(string $ownerType, string $ownerCode, string $configKey, string $scopeType, string $scopeId): string
    {
        return 'ptadmin:config:value:'.implode(':', [$ownerType, $ownerCode, $configKey, $scopeType, $scopeId]);
    }

    private function assertScope(string $scopeType, string $scopeId): void
    {
        if ($scopeType !== 'global' || $scopeId !== '') {
            throw new ConfigException('Only the global configuration scope is available.', 'config_scope_not_available');
        }
    }

    /** @return array<string, mixed> */
    private function definitionPayload(ConfigDefinition $definition): array
    {
        return [
            'id' => (int) $definition->id,
            'group_code' => (string) $definition->group_code,
            'group_title' => ConfigGroups::all()[(string) $definition->group_code] ?? '',
            'config_key' => (string) $definition->config_key,
            'owner_type' => (string) $definition->owner_type,
            'owner_code' => (string) $definition->owner_code,
            'title' => (string) $definition->title,
            'description' => (string) $definition->description,
            'icon' => (string) ($definition->icon ?: 'general'),
            'exposure' => (string) ($definition->exposure ?: 'internal'),
            'activation_mode' => (string) ($definition->activation_mode ?: 'immediate'),
            'schema' => (array) $definition->schema_json,
            'checksum' => (string) $definition->checksum,
            'status' => (bool) $definition->status,
        ];
    }

    private static function schemaName(string $configKey, mixed $name): string
    {
        $candidate = is_string($name) && $name !== '' ? $name : $configKey;
        $normalized = (string) preg_replace('/[^a-z0-9_]+/', '_', strtolower($candidate));
        if (preg_match('/^[a-z][a-z0-9_]{0,47}$/', $normalized) === 1) {
            return $normalized;
        }

        return (string) preg_replace('/[^a-z0-9_]+/', '_', strtolower(str_replace(['.', '-'], '_', $configKey)));
    }
}
