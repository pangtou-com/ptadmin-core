<?php

declare(strict_types=1);

namespace PTAdmin\Core\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use PTAdmin\Admin\Auth\AuthorizationService;
use PTAdmin\Admin\Models\Admin;
use PTAdmin\Core\Http\Responses\AdminResponse;
use PTAdmin\Core\Tasks\TaskException;
use PTAdmin\Core\Tasks\PendingTaskDispatcher;
use PTAdmin\Core\Tasks\TaskManager;
use PTAdmin\Core\Tasks\TaskHistoryCleaner;
use PTAdmin\Core\Tasks\TaskEventStream;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class TaskController extends Controller
{
    private AuthorizationService $authorization;

    public function __construct(AuthorizationService $authorization, private readonly PendingTaskDispatcher $dispatcher)
    {
        $this->authorization = $authorization;
    }

    public function create(Request $request, TaskManager $tasks): JsonResponse
    {
        $payload = $request->all();
        $type = trim((string) ($payload['type'] ?? ''));
        try {
            // 模块任务必须经过模块自己的载荷校验和提交接口，通用入口只创建内置类型。
            if ($type === TaskManager::CLOUD_PACKAGE) {
                throw new TaskException('云安装任务必须通过云市场交付接口创建。', 'forbidden');
            }
            if (in_array($type, [TaskManager::CORE_UPDATE, TaskManager::ADMIN_FRONTEND_UPDATE], true)) {
                throw new TaskException('系统更新必须通过版本与更新入口提交目标版本。', 'forbidden');
            }
            TaskManager::permissionFor($type);
            $this->assertTaskPermission($request, $type, 'create');
            $data = $payload['payload'] ?? [];
            if (!is_array($data)) {
                return AdminResponse::error(42200, 'Task payload must be an object.', null, 422);
            }
            if (in_array($type, [TaskManager::ADDON_INSTALL, TaskManager::ADDON_UPDATE], true)) {
                $request->validate(['payload.code' => ['sometimes', 'string', 'regex:/^[a-z][a-z0-9._-]{1,63}$/']]);
                // 未指定编码的本地包在解包后解析默认选择，更新不能提前覆盖已保存的对象。
                if (isset($data['code']) || isset($data['usage_permissions'])) {
                    $data['usage_permissions'] = app(\PTAdmin\Addon\Lifecycle\AddonUsagePermissions::class)
                        ->selection($data['code'] ?? '', $data['usage_permissions'] ?? null);
                }
            }
            $idempotencyKey = $payload['idempotency_key'] ?? $request->header('Idempotency-Key');
            $result = $tasks->create($type, $data, $this->requestId($request), (int) ($payload['max_attempts'] ?? 1), is_string($idempotencyKey) ? $idempotencyKey : null);
            if (isset($data['usage_permissions']) && ($result['payload']['usage_permissions'] ?? null) !== $data['usage_permissions']) {
                throw new TaskException('授权对象已变化，请重新确认安装任务。', 'idempotency_key_conflict');
            }
            $this->dispatcher->dispatch($result);
            return AdminResponse::success('', $result, 201);
        } catch (TaskException $exception) {
            return $this->error($exception);
        }
    }

    public function list(Request $request, TaskManager $tasks): JsonResponse
    {
        if ($request->query('scope') !== 'maintenance_history') {
            return AdminResponse::success('', $tasks->list((int) $request->query('limit', 50)));
        }
        $input = $request->validate([
            'limit' => 'sometimes|integer|min:1|max:100',
            'cursor' => 'sometimes|string|max:512',
            'status' => 'sometimes|in:succeeded,failed,blocked,cancelled',
        ]);
        try {
            return AdminResponse::success('', $tasks->history((int) ($input['limit'] ?? 20), $input['cursor'] ?? null, $input['status'] ?? null));
        } catch (TaskException $exception) {
            return $this->error($exception);
        }
    }

    public function cleanup(TaskHistoryCleaner $cleaner): JsonResponse
    {
        return AdminResponse::success('', $cleaner->clean());
    }

    public function show(string $taskId, Request $request, TaskManager $tasks): JsonResponse
    {
        try {
            $task = $tasks->get($taskId);
            $admin = $this->assertTaskPermissionForTask($task, $request, 'view');
            // 固定系统任务已通过创始人身份校验，不再查询可分配权限。
            if (TaskManager::requiresFounder((string) $task['type']) || $this->authorization->allows($admin, 'create', $tasks->resourceFor((string) $task['type']))) {
                $this->dispatcher->dispatch($task);
            }
            return AdminResponse::success('', $task);
        } catch (TaskException $exception) {
            return $this->error($exception);
        }
    }

    public function events(string $taskId, Request $request, TaskManager $tasks): JsonResponse
    {
        try {
            $task = $tasks->get($taskId);
            $this->assertTaskPermissionForTask($task, $request, 'view');
            return AdminResponse::success('', $tasks->events($taskId, (int) $request->query('cursor', 0), (int) $request->query('limit', 100)));
        } catch (TaskException $exception) {
            return $this->error($exception);
        }
    }

    public function stream(string $taskId, Request $request, TaskManager $tasks, TaskEventStream $stream): StreamedResponse|JsonResponse
    {
        try {
            $task = $tasks->get($taskId);
            $this->assertTaskPermissionForTask($task, $request, 'view');
        } catch (TaskException $exception) {
            return $this->error($exception);
        }
        $cursor = max(0, (int) $request->query('cursor', $request->header('Last-Event-ID', '0')));
        // 执行由创建/详情接口调度；长连接只读文件，不能把 after-response 执行拖到流结束后。
        return response()->stream(static function () use ($stream, $taskId, $cursor): void {
            foreach ($stream->frames($taskId, $cursor) as $frame) {
                if (connection_aborted()) {
                    break;
                }
                echo $frame;
                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();
            }
        }, 200, [
            'Content-Type' => 'text/event-stream; charset=UTF-8',
            'Cache-Control' => 'no-cache, no-store, no-transform',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    public function retry(string $taskId, Request $request, TaskManager $tasks): JsonResponse
    {
        try {
            $task = $tasks->get($taskId);
            $this->assertTaskPermission($request, (string) ($task['type'] ?? ''), 'update');
            $result = $tasks->retry($taskId, $this->requestId($request));
            $this->dispatcher->dispatch($result);
            return AdminResponse::success('', $result);
        } catch (TaskException $exception) {
            return $this->error($exception);
        }
    }

    public function cancel(string $taskId, Request $request, TaskManager $tasks): JsonResponse
    {
        try {
            $task = $tasks->get($taskId);
            $this->assertTaskPermission($request, (string) ($task['type'] ?? ''), 'update');
            return AdminResponse::success('', $tasks->cancel($taskId, 'Task cancelled by administrator.', $this->requestId($request)));
        } catch (TaskException $exception) {
            return $this->error($exception);
        }
    }

    public function confirmSchema(string $taskId, Request $request, TaskManager $tasks, \PTAdmin\Core\Tasks\TaskStore $store): JsonResponse
    {
        $input = $request->validate(['confirmation_id' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D']]);
        try {
            $task = $tasks->get($taskId);
            $admin = $this->assertTaskPermission($request, $task['type'], 'create');
            if (!in_array($task['type'], [TaskManager::CORE_UPDATE, TaskManager::ADDON_INSTALL, TaskManager::ADDON_UPDATE, TaskManager::CLOUD_PACKAGE], true)
                || ($task['type'] === TaskManager::CORE_UPDATE && !$admin->is_founder)) {
                throw new TaskException('当前账号不能确认该任务的数据结构变更。', 'forbidden');
            }
            (new \PTAdmin\Core\Tasks\SchemaConfirmationStore($store->taskDirectory($taskId)))->approve($input['confirmation_id'], (int) $admin->id);
            return AdminResponse::success('', $tasks->get($taskId));
        } catch (TaskException $exception) {
            return $this->error($exception);
        } catch (\RuntimeException $exception) {
            return AdminResponse::error(40900, $exception->getMessage(), null, 409);
        }
    }

    private function assertTaskPermission(Request $request, string $type, string $ability): Admin
    {
        if (TaskManager::requiresFounder($type)) {
            $founder = app(\PTAdmin\Admin\Auth\FounderAccess::class)->resolve($request);
            if ($founder === null) {
                throw new TaskException('此任务仅允许启用的创始人账号操作。', 'forbidden');
            }
            return $founder;
        }
        $admin = \PTAdmin\Admin\Facades\AdminAuth::user();
        if (!$admin instanceof Admin) {
            throw new TaskException('The administrator account is unavailable.', 'unauthorized');
        }
        $resource = app(TaskManager::class)->resourceFor($type);
        if (!$this->authorization->allows($admin, $ability, $resource)) {
            throw new TaskException('You are not allowed to manage this task.', 'forbidden', ['resource' => $resource, 'ability' => $ability]);
        }
        return $admin;
    }

    /** @param array<string, mixed> $task */
    private function assertTaskPermissionForTask(array $task, Request $request, string $ability): Admin
    {
        return $this->assertTaskPermission($request, (string) ($task['type'] ?? ''), $ability);
    }

    private function requestId(Request $request): ?string
    {
        $value = $request->attributes->get('ptadmin.request_id');
        return is_string($value) ? $value : null;
    }

    private function error(TaskException $exception): JsonResponse
    {
        $status = match ($exception->errorCode) {
            'task_in_progress' => 409,
            'task_not_found' => 404,
            'unauthorized' => 401,
            'forbidden' => 403,
            default => 422,
        };
        $code = match ($status) {
            401 => 40100,
            403 => 40300,
            404 => 40400,
            409 => 40900,
            default => 42200,
        };

        return AdminResponse::error($code, $exception->getMessage(), ['error_code' => $exception->errorCode, 'details' => $exception->details], $status);
    }
}
