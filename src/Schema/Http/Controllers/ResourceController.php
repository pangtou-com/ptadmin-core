<?php

declare(strict_types=1);

namespace PTAdmin\Schema\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use PTAdmin\Addon\Frontend\FrontendRegistry;
use PTAdmin\Admin\Facades\AdminAuth;
use PTAdmin\Schema\Contract\CreateResourceInput;
use PTAdmin\Schema\Contract\SchemaError;
use PTAdmin\Schema\Meta\Models\Resource;
use PTAdmin\Schema\Contracts\ResourceServiceInterface;
use PTAdmin\Schema\Support\Protocol;

/**
 * 资源、草稿、版本和资源状态管理 API。
 */
final class ResourceController extends Controller
{
    public function options(Request $request): JsonResponse
    {
        return $this->respond(static function () use ($request): array {
            $query = Resource::query()
                ->where('status', 'active')
                ->whereNotNull('active_version_id')
                ->orderBy('title')
                ->orderBy('resource_key');
            foreach (['source_type', 'owner_type', 'owner_code', 'namespace', 'design_flow_id'] as $field) {
                if ($request->filled($field)) {
                    $query->where($field, $request->query($field));
                }
            }
            if ($request->filled('keyword')) {
                $keyword = '%'.$request->query('keyword').'%';
                $query->where(static function ($nested) use ($keyword): void {
                    $nested->where('resource_key', 'like', $keyword)->orWhere('title', 'like', $keyword);
                });
            }
            $limit = min(100, max(1, $request->integer('limit', 100)));

            return ['results' => $query->limit($limit)->get()->map(static fn (Resource $resource): array => [
                'value' => $resource->resource_key,
                'label' => $resource->title !== '' ? $resource->title : $resource->resource_key,
                'resource_key' => $resource->resource_key,
                'description' => (string) $resource->description,
                'source_type' => (string) $resource->source_type,
                'owner_type' => (string) $resource->owner_type,
                'owner_code' => (string) $resource->owner_code,
                'version' => (int) $resource->active_version_id,
            ])->all()];
        });
    }

    public function index(Request $request, ResourceServiceInterface $resources): JsonResponse
    {
        return $this->respond(static function () use ($request, $resources): mixed {
            $query = $request->only(['keyword', 'namespace', 'source_type', 'owner_type', 'owner_code', 'status', 'design_scope']);
            foreach (['page', 'limit'] as $field) {
                if ($request->query->has($field)) {
                    $query[$field] = $request->integer($field);
                }
            }

            return $resources->listResources($query);
        });
    }

    public function store(Request $request, ResourceServiceInterface $resources, FrontendRegistry $frontend): JsonResponse
    {
        return $this->respond(static function () use ($request, $resources, $frontend): mixed {
            $input = new CreateResourceInput($request->all());
            $flowId = trim($input->design_flow_id);
            if ($flowId !== '') {
                $flow = $frontend->designFlow($flowId);
                if ($flow === null) {
                    throw new SchemaError('design_flow_unavailable', '所选设计流程已不可用，请重新选择。');
                }
                $permission = $flow['permission'] ?? '';
                if ($permission !== '' && !AdminAuth::can($permission)) {
                    throw new SchemaError('forbidden', '没有使用所选设计流程的权限。', ['design_flow_id' => $flowId]);
                }
                if (trim($input->namespace) !== ($flow['namespace'] ?? 'app')) {
                    throw new SchemaError('design_flow_unavailable', '命名空间由设计流程确定，不能修改。', ['design_flow_id' => $flowId]);
                }
            }
            return $resources->createResource($input);
        });
    }

    public function show(string $resource, ResourceServiceInterface $resources): JsonResponse
    {
        return $this->respond(fn (): mixed => $resources->getResource($resource));
    }

    public function draft(string $resource, ResourceServiceInterface $resources): JsonResponse
    {
        return $this->respond(fn (): mixed => $resources->getDraftSchema($resource));
    }

    public function beginDraftEdit(string $resource, ResourceServiceInterface $resources): JsonResponse
    {
        return $this->respond(fn (): mixed => $resources->beginDraftEdit($resource));
    }

    public function recovery(string $resource, \PTAdmin\Schema\Meta\Service\DraftRecoveryService $recovery): JsonResponse
    {
        return $this->respond(fn (): array => $recovery->info($resource));
    }

    public function resetDraft(string $resource, Request $request, \PTAdmin\Schema\Meta\Service\DraftRecoveryService $recovery): JsonResponse
    {
        return $this->respond(function () use ($resource, $request, $recovery): array {
            $checksum = $request->input('expected_checksum');
            $activeVersion = $request->input('expected_active_version');
            if (!is_string($checksum) || $checksum === '' || filter_var($activeVersion, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                throw new \InvalidArgumentException('expected_checksum 和 expected_active_version 是必填项。');
            }
            return $recovery->reset($resource, $checksum, (int) $activeVersion);
        });
    }

    public function saveDraft(string $resource, Request $request, ResourceServiceInterface $resources): JsonResponse
    {
        return $this->respond(fn (): mixed => $resources->saveDraftSchema(array_merge($this->schemaInput($request), ['resource' => $resource])));
    }

    public function purgeRetiredField(string $resource, string $field, Request $request, \PTAdmin\Schema\Publish\Service\RetiredFieldPurger $purger): JsonResponse
    {
        return $this->respond(function () use ($resource, $field, $request, $purger): array {
            $input = $request->validate([
                'confirmation' => ['required', 'string'], 'expected_checksum' => ['required', 'string'],
                'expected_active_version' => ['required', 'integer', 'min:1'],
            ]);
            return $purger->purge($resource, $field, $input['confirmation'], $input['expected_checksum'],
                (int) $input['expected_active_version'], (string) app(\PTAdmin\Admin\Auth\AdminAuth::class)->id());
        });
    }

    public function activeVersion(string $resource, ResourceServiceInterface $resources): JsonResponse
    {
        return $this->respond(fn (): mixed => $resources->getActiveVersion($resource));
    }

    public function syncCode(string $resource, Request $request, ResourceServiceInterface $resources): JsonResponse
    {
        return $this->respond(fn (): mixed => $resources->syncCodeResource(array_merge($this->schemaInput($request), ['resource' => $resource])));
    }

    /** Schema JSON 不能用 Laravel 的关联数组解码丢失任意空对象。 */
    private function schemaInput(Request $request): array
    {
        if (!$request->isJson()) {
            return $request->all();
        }
        try {
            $input = Protocol::decode($request->getContent());
        } catch (\JsonException $error) {
            throw new \InvalidArgumentException('Schema request JSON is invalid.', previous: $error);
        }
        if (!is_array($input)) {
            throw new \InvalidArgumentException('Schema request must contain an object.');
        }
        $parameters = $request->all();
        if (is_array($input['schema'] ?? null) && array_key_exists('extensions', $input['schema'])) {
            $parameters['schema']['extensions'] = $input['schema']['extensions'];
        }
        return $parameters;
    }

    public function versions(string $resource, Request $request, ResourceServiceInterface $resources): JsonResponse
    {
        return $this->respond(static function () use ($resource, $request, $resources): mixed {
            $query = ['resource' => $resource];
            foreach (['page', 'limit'] as $field) {
                if ($request->query->has($field)) {
                    $query[$field] = $request->integer($field);
                }
            }

            return $resources->listVersions($query);
        });
    }

    public function version(string $resource, int $version, ResourceServiceInterface $resources): JsonResponse
    {
        return $this->respond(fn (): mixed => $resources->getVersion([
            'resource' => $resource,
            'version' => ['version_id' => $version],
        ]));
    }

    public function deleteDraft(string $resource, ResourceServiceInterface $resources): JsonResponse
    {
        return $this->respond(static function () use ($resource, $resources): array {
            $resources->deleteDraftResource($resource);

            return ['deleted' => true, 'resource' => $resource];
        });
    }

    public function enable(string $resource, ResourceServiceInterface $resources): JsonResponse
    {
        return $this->status($resource, $resources, 'enableResource');
    }

    public function disable(string $resource, ResourceServiceInterface $resources): JsonResponse
    {
        return $this->status($resource, $resources, 'disableResource');
    }

    public function archive(string $resource, ResourceServiceInterface $resources): JsonResponse
    {
        return $this->status($resource, $resources, 'archiveResource');
    }

    public function rebuildProjection(string $resource, \PTAdmin\Schema\Contracts\PublishServiceInterface $publish): JsonResponse
    {
        return $this->respond(fn (): mixed => $publish->rebuildFieldsProjection($resource));
    }

    private function status(string $resource, ResourceServiceInterface $resources, string $method): JsonResponse
    {
        return $this->respond(static function () use ($resource, $resources, $method): array {
            $resources->{$method}($resource);

            return ['resource' => $resource, 'status' => match ($method) {
                'enableResource' => 'active',
                'disableResource' => 'disabled',
                default => 'archived',
            }];
        });
    }
}
