<?php

declare(strict_types=1);

namespace PTAdmin\Core\Updates;

use PTAdmin\Core\Tasks\SchemaConfirmationStore;

/** 维护期仅开放本次任务的进度与 Schema 确认，不启动应用或放行业务请求。 */
final class UpdateConfirmationEndpoint
{
    public function __construct(private readonly SchemaConfirmationStore $store, private readonly string $taskPath)
    {
    }

    public function handle(string $method, string $path, string $authorization, array $input = []): ?array
    {
        $stream = $method === 'GET' && $path === $this->taskPath.'/stream';
        $read = $method === 'GET' && $path === $this->taskPath;
        $approve = $method === 'POST' && $path === $this->taskPath.'/schema-confirmation';
        if (!$stream && !$read && !$approve) {
            return null;
        }
        try {
            $actor = $this->store->authenticate(str_starts_with($authorization, 'Bearer ') ? substr($authorization, 7) : '');
        } catch (\RuntimeException $error) {
            return ['status' => 403, 'body' => ['code' => 40300, 'message' => $error->getMessage(), 'data' => null]];
        }
        try {
            if ($approve) {
                if (!isset($input['confirmation_id']) || !is_string($input['confirmation_id']) || preg_match('/^[a-f0-9]{64}$/D', $input['confirmation_id']) !== 1) {
                    throw new \RuntimeException('请提交当前数据结构变更的确认编号。');
                }
                $state = $this->store->approve($input['confirmation_id'], $actor);
            } else {
                $state = $this->store->state();
            }
            $snapshot = array_intersect_key($state, array_flip([
                'task_id', 'type', 'status', 'stage', 'progress', 'message', 'updated_at', 'created_at',
                'schema_confirmation', 'error_code', 'error_message', 'attempt',
            ])) + ['can_retry' => false, 'can_cancel' => false];
            return ['status' => 200, 'stream' => $stream, 'body' => ['code' => 0, 'message' => '', 'data' => $snapshot]];
        } catch (\RuntimeException $error) {
            return ['status' => 409, 'body' => ['code' => 40900, 'message' => $error->getMessage(), 'data' => null]];
        }
    }
}
