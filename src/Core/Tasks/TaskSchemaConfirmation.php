<?php

declare(strict_types=1);

namespace PTAdmin\Core\Tasks;

use RuntimeException;

/** 在原安装进程内等待确认，保留调用栈、插件备份及更新锁，随后继续执行。 */
final class TaskSchemaConfirmation
{
    private ?string $taskId = null;

    public function __construct(private readonly TaskStore $store, private readonly TaskManager $tasks)
    {
    }

    public function run(string $taskId, callable $operation): mixed
    {
        $task = $this->tasks->getForExecution($taskId);
        if (!in_array($task['type'], [TaskManager::ADDON_INSTALL, TaskManager::ADDON_UPDATE, TaskManager::CLOUD_PACKAGE, TaskManager::CORE_UPDATE], true)) {
            return $operation();
        }
        $previous = $this->taskId;
        $this->taskId = $taskId;
        try {
            return $operation();
        } finally {
            $this->taskId = $previous;
        }
    }

    public function confirm(array $resources, callable $publish): bool
    {
        if ($this->taskId === null) {
            return false;
        }
        $taskId = $this->taskId;
        $task = $this->tasks->get($taskId);
        $store = new SchemaConfirmationStore($this->store->taskDirectory($taskId));
        $request = $store->request($resources, (int) config('ptadmin.tasks.schema_confirmation_timeout', 1800));
        $lastHeartbeat = 0;
        try {
            while (true) {
                $state = $store->state();
                $confirmation = $state['schema_confirmation'];
                if ($state['status'] !== 'running' || $confirmation['id'] !== $request['schema_confirmation']['id']) {
                    throw new RuntimeException('Schema 确认任务已停止。');
                }
                if (strtotime($confirmation['expires_at']) <= time()) {
                    throw new RuntimeException('等待 Schema 变更确认超时，本次操作未完成。');
                }
                if ($confirmation['status'] === 'approved') {
                    break;
                }
                if (time() - $lastHeartbeat >= 5) {
                    $this->tasks->heartbeat($taskId, 'awaiting_schema_confirmation', $task['progress'], $state['message']);
                    $lastHeartbeat = time();
                }
                usleep(200000);
            }
            $this->tasks->heartbeat($taskId, 'sync_resources', $task['progress'], '正在发布已确认的数据结构变更。');
            $publish();
            return true;
        } finally {
            $store->clear();
        }
    }
}
