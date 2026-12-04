<?php

declare(strict_types=1);

namespace PTAdmin\Schema\SchemaFile;

use PTAdmin\Schema\Contract\CheckDraftResult;
use PTAdmin\Schema\Contract\SchemaError;
use PTAdmin\Schema\Contract\ValidationIssue;
use PTAdmin\Schema\Contracts\PublishServiceInterface;
use PTAdmin\Schema\Contracts\ResourceServiceInterface;
use PTAdmin\Schema\Meta\Models\PublishTask;
use PTAdmin\Schema\Meta\Models\Resource;
use PTAdmin\Schema\Meta\Models\ResourceVersion;
use PTAdmin\Schema\Meta\Service\ResourceService;
use PTAdmin\Schema\Runtime\RuntimeCacheStore;
use PTAdmin\Schema\Runtime\RuntimeRegistry;
use PTAdmin\Schema\Runtime\RuntimeRegistryValidator;
use RuntimeException;

final class SchemaFileSynchronizer
{
    public function __construct(
        private Loader $loader,
        private ResourceServiceInterface $resources,
        private PublishServiceInterface $publish,
        private ?RuntimeCacheStore $runtimeCache = null,
        private ?RuntimeRegistry $runtimeRegistry = null,
        private ?RuntimeRegistryValidator $runtimeValidator = null,
        private ?\PTAdmin\Core\Tasks\TaskSchemaConfirmation $taskConfirmation = null,
    ) {
    }

    /**
     * @param list<array{path:string,relative_path:string,owner_type:string,owner_code:string,source:string}> $files
     * @return list<array{resource:string,path:string,status:string,risk:string,checksum:string}>
     */
    public function sync(array $files, bool $draftOnly = false, bool $validateRuntime = true): array
    {
        $definitions = $this->loadAll($files);
        $unchanged = $this->resources instanceof ResourceService ? $this->unchangedCodeResources($definitions) : [];
        $results = [];
        $confirmations = [];
        foreach ($definitions as $definition) {
            $resourceKey = $definition['resource'];
            if (isset($unchanged[$resourceKey])) {
                [$checksum, $activeMatches] = $unchanged[$resourceKey];
            } else {
                $sync = $this->resources->syncCodeResource([
                    'resource' => $resourceKey,
                    'schema' => $definition['schema']->toArray(),
                    'table_name' => $definition['table_name'],
                    'migration_owner' => $definition['migration_owner'],
                    'owner_type' => $definition['owner_type'],
                    'owner_code' => $definition['owner_code'],
                    'summary' => ['path' => $definition['path'], 'source' => $definition['source']],
                ]);
                $checksum = (string) ($sync->version?->checksum ?? '');
                $activeMatches = ($sync->version->status ?? '') === 'active' || ResourceVersion::query()
                    ->whereIn('resource_id', Resource::query()->select('id')->where('resource_key', $resourceKey))
                    ->where('status', 'active')->where('checksum', $checksum)->exists();
            }
            if ($activeMatches) {
                $results[] = $this->result($definition, 'unchanged', 'safe', $checksum);
                continue;
            }
            if ($draftOnly) {
                $results[] = $this->result($definition, 'draft', 'unchecked', $checksum);
                continue;
            }

            $checked = $this->publish->checkDraft([
                'resource' => $resourceKey,
                'expected_checksum' => $checksum,
            ]);
            $this->assertDraftValid($checked, $resourceKey);
            $risk = (string) ($checked->migration_plan?->risk ?? 'safe');
            if ($risk !== 'safe') {
                $results[] = $this->result($definition, 'blocked', $risk, $checksum);
                $confirmations[] = [
                    'resource' => $resourceKey, 'risk' => $risk, 'checksum' => $checksum,
                    'path' => $definition['path'], 'source_sha256' => hash_file('sha256', $definition['path']),
                    'plan_sha256' => hash('sha256', json_encode($checked->migration_plan->toArray(), JSON_THROW_ON_ERROR)),
                    'changes' => array_map(static fn ($step): array => $step->toArray(), $checked->migration_plan->steps),
                ];
                continue;
            }
            $this->runtimeCache?->clear();
            $this->publish->publishDraft([
                'resource' => $resourceKey,
                'expected_checksum' => $checksum,
            ]);
            $results[] = $this->result($definition, 'published', $risk, $checksum);
        }

        if ($confirmations !== [] && $this->taskConfirmation !== null) {
            $public = array_map(static fn (array $item): array => array_intersect_key($item, array_flip(['resource', 'risk', 'changes'])), $confirmations);
            $confirmed = $this->taskConfirmation->confirm($public, function () use ($confirmations): void {
                $this->assertConfirmedDrafts($confirmations);
                foreach ($confirmations as $item) {
                    $this->publish($item['resource'], $item['risk'] === 'destructive', $item['checksum'], $item['plan_sha256']);
                }
            });
            if ($confirmed) {
                foreach ($results as &$result) {
                    if ($result['status'] === 'blocked') {
                        $result['status'] = 'published';
                    }
                }
                unset($result);
            }
        }

        if ($validateRuntime && !$draftOnly) {
            $this->validateRuntime(array_map(static fn (array $definition): string => $definition['resource'], $definitions));
        }

        return $results;
    }

    /** 仅跳过内容和归属均相同的写入。已有未发布草稿仍须执行后续校验和发布流程。 */
    private function unchangedCodeResources(array $definitions): array
    {
        $matches = [];
        foreach (array_chunk($definitions, 300) as $batch) {
            $versions = ResourceVersion::query()->select('checksum')->whereColumn('resource_id', 'schema_resources.id');
            $stored = Resource::query()->whereIn('resource_key', array_column($batch, 'resource'))
                ->where('source_type', 'code')
                ->select(['resource_key', 'owner_type', 'owner_code', 'table_name', 'migration_owner', 'status'])
                ->addSelect(['active_checksum' => (clone $versions)->where('status', 'active')->limit(1),
                    'draft_checksum' => (clone $versions)->where('status', 'draft')->limit(1),
                    'running_task' => PublishTask::query()->select('id')->whereColumn('resource_id', 'schema_resources.id')
                        ->where('status', 'running')->limit(1)])
                ->toBase()->get()->keyBy('resource_key');
            foreach ($batch as $definition) {
                $key = $definition['resource'];
                $row = $stored->get($key);
                if ($row === null || !in_array($row->owner_type, ['core', 'app', 'addon'], true)
                    || $row->owner_code === '' || $row->owner_type !== $definition['owner_type']
                    || $row->owner_code !== $definition['owner_code']
                    || ($definition['table_name'] !== '' && $row->table_name !== $definition['table_name'])
                    || $row->migration_owner !== $definition['migration_owner']) {
                    continue;
                }
                $checksum = $definition['schema']->checksum();
                $activeMatches = $row->active_checksum === $checksum;
                $draftCanBeReused = $row->draft_checksum === $checksum && $row->status !== 'archived' && $row->running_task === null;
                if (($row->draft_checksum === null && $activeMatches) || $draftCanBeReused) {
                    $matches[$key] = [$checksum, $activeMatches];
                }
            }
        }
        return $matches;
    }

    /** Create and publish missing user-editable resources from addon presets without replacing existing resources. */
    public function syncCustomPresets(array $files): int
    {
        $created = 0;
        $presets = [];
        foreach ($files as $file) {
            $presets[] = $this->loader->resourceFromFile($file['path']) + $file;
        }
        $existing = [];
        foreach (array_chunk(array_column($presets, 'resource'), 300) as $keys) {
            $existing += array_fill_keys(Resource::query()->whereIn('resource_key', $keys)->pluck('resource_key')->all(), true);
        }
        foreach ($presets as $definition) {
            $resourceKey = $definition['resource'];
            if (isset($existing[$resourceKey])) {
                continue;
            }
            $schema = $definition['schema'];
            $body = $schema->toArray();
            $this->resources->createResource([
                'namespace' => str_contains($resourceKey, '.') ? explode('.', $resourceKey, 2)[0] : '',
                'name' => $body['name'],
                'title' => $body['title'],
                'description' => $body['description'] ?? '',
                'source_type' => 'custom',
                'owner_type' => $definition['owner_type'],
                'owner_code' => $definition['owner_code'],
                'table_name' => $definition['table_name'],
                'migration_owner' => $definition['migration_owner'],
                'design_flow_id' => $definition['metadata']['design_flow_id'] ?? '',
            ]);
            $saved = $this->resources->saveDraftSchema(['resource' => $resourceKey, 'schema' => $schema->toArray()]);
            $checksum = (string) $saved->checksum;
            $checked = $this->publish->checkDraft(['resource' => $resourceKey, 'expected_checksum' => $checksum]);
            if (empty($checked->validation_result->passed) || !empty($checked->migration_plan->destructive)) {
                throw new RuntimeException('Schema preset failed initial validation: '.$resourceKey);
            }
            $published = $this->publish->publishDraft(['resource' => $resourceKey, 'expected_checksum' => $checksum]);
            if ($published->task->status !== 'succeeded') {
                throw new RuntimeException('Schema preset initial publication did not finish: '.$resourceKey);
            }
            $existing[$resourceKey] = true;
            $created++;
        }

        return $created;
    }

    /** @return array{resource:string,status:string,risk:string,checksum:string} */
    public function publish(string $resourceKey, bool $force = false, ?string $expectedChecksum = null, ?string $expectedPlan = null): array
    {
        $resource = Resource::query()->where('resource_key', trim($resourceKey))->first();
        if (!$resource) {
            throw new RuntimeException('Schema resource not found: '.$resourceKey);
        }
        $draft = $resource->versions()->where('status', 'draft')->first();
        if (!$draft) {
            throw new RuntimeException('Schema resource has no draft: '.$resourceKey);
        }
        $checksum = (string) $draft->checksum;
        if ($expectedChecksum !== null && !hash_equals($expectedChecksum, $checksum)) {
            throw new RuntimeException('Schema '.$resourceKey.' 的草稿已变化，请重新确认。');
        }
        $checked = $this->publish->checkDraft([
            'resource' => $resourceKey,
            'expected_checksum' => $checksum,
        ]);
        $this->assertDraftValid($checked, $resourceKey);
        if ($expectedPlan !== null && !hash_equals($expectedPlan, hash('sha256', json_encode($checked->migration_plan->toArray(), JSON_THROW_ON_ERROR)))) {
            throw new RuntimeException('Schema '.$resourceKey.' 的发布计划已变化，请重新确认。');
        }
        $risk = (string) ($checked->migration_plan?->risk ?? 'safe');
        if ($risk === 'destructive' && !$force) {
            throw new RuntimeException('Destructive Schema changes require --force: '.$resourceKey);
        }
        if ($risk === 'destructive') {
            $this->publish->approveDraft([
                'resource' => $resourceKey,
                'expected_checksum' => $checksum,
                'approved_by' => 'schema:publish',
            ]);
        }
        $this->runtimeCache?->clear();
        $this->publish->publishDraft([
            'resource' => $resourceKey,
            'expected_checksum' => $checksum,
        ]);
        $this->validateRuntime([$resourceKey]);

        return ['resource' => $resourceKey, 'status' => 'published', 'risk' => $risk, 'checksum' => $checksum];
    }

    /** 确认后先核对整批草稿和源码，再开始逐项发布，防止误批后来修改的内容。 */
    private function assertConfirmedDrafts(array $confirmations): void
    {
        $resources = Resource::query()->whereIn('resource_key', array_column($confirmations, 'resource'))
            ->with(['versions' => static fn ($query) => $query->where('status', 'draft')])->get()->keyBy('resource_key');
        foreach ($confirmations as $item) {
            $draft = $resources->get($item['resource'])?->versions->first();
            if ($draft === null || !hash_equals($item['checksum'], $draft->checksum)
                || !is_file($item['path']) || !hash_equals($item['source_sha256'], hash_file('sha256', $item['path']))) {
                throw new RuntimeException('Schema '.$item['resource'].' 的草稿或源码已变化，本次确认已失效。');
            }
        }
    }

    private function assertDraftValid(CheckDraftResult $checked, string $resourceKey): void
    {
        if ($checked->validation_result?->passed) {
            return;
        }
        $errors = array_map(
            static fn (ValidationIssue $issue): string => $issue->path.'：'.$issue->message,
            $checked->validation_result->errors ?? [],
        );
        throw new SchemaError(
            'invalid_schema_change',
            'Schema '.$resourceKey." 草稿校验失败，不能通过 --force 跳过。请先处理以下问题：\n".implode("\n", $errors),
            ['resource_key' => $resourceKey],
            array_map(static fn (ValidationIssue $issue): array => $issue->toArray(), $checked->validation_result->errors ?? []),
            stage: 'checking',
        );
    }

    /** @param list<string> $resourceKeys */
    private function validateRuntime(array $resourceKeys): void
    {
        if ($this->runtimeRegistry !== null && $this->runtimeValidator !== null) {
            $this->runtimeValidator->assertValid($this->runtimeRegistry->build(), $resourceKeys);
        }
    }

    /**
     * @param list<array{path:string,relative_path:string,owner_type:string,owner_code:string,source:string}> $files
     * @return list<array{resource:string,table_name:string,migration_owner:string,schema:\PTAdmin\Schema\Definition\Schema,metadata:array<string,mixed>,path:string,owner_type:string,owner_code:string,source:string}>
     */
    private function loadAll(array $files): array
    {
        $definitions = [];
        $owners = [];
        foreach ($files as $file) {
            try {
                $definition = $this->loader->resourceFromFile($file['path']);
            } catch (\Throwable $exception) {
                throw new RuntimeException('Unable to load Schema file '.$file['path'].': '.$exception->getMessage(), 0, $exception);
            }
            $resourceKey = $definition['resource'];
            $expected = preg_replace('/\.schema\.jsonc?$/i', '', basename($file['path'])) ?? '';
            if ($expected !== $resourceKey) {
                throw new RuntimeException(sprintf(
                    'Schema filename must match its resource key: %s declares %s.',
                    $file['path'],
                    $resourceKey
                ));
            }
            $issues = $definition['schema']->validate();
            if ($issues !== []) {
                throw new RuntimeException(sprintf(
                    'Schema file %s is invalid at %s: %s',
                    $file['path'],
                    (string) ($issues[0]['path'] ?? ''),
                    (string) ($issues[0]['message'] ?? 'validation failed')
                ));
            }
            if (isset($owners[$resourceKey])) {
                throw new RuntimeException(sprintf(
                    'Schema resource %s is declared more than once: %s and %s.',
                    $resourceKey,
                    $owners[$resourceKey],
                    $file['path']
                ));
            }
            $owners[$resourceKey] = $file['path'];
            $definitions[] = $definition + [
                'path' => $file['path'],
                'owner_type' => $file['owner_type'],
                'owner_code' => $file['owner_code'],
                'source' => $file['source'],
            ];
        }

        return $definitions;
    }

    /**
     * @param array{resource:string,path:string} $definition
     * @return array{resource:string,path:string,status:string,risk:string,checksum:string}
     */
    private function result(array $definition, string $status, string $risk, string $checksum): array
    {
        return [
            'resource' => $definition['resource'],
            'path' => $definition['path'],
            'status' => $status,
            'risk' => $risk,
            'checksum' => $checksum,
        ];
    }
}
