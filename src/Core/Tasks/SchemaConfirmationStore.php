<?php

declare(strict_types=1);

namespace PTAdmin\Core\Tasks;

use RuntimeException;

/** 维护模式也可读写的任务确认记录；不加载 Laravel、插件或数据库。 */
final class SchemaConfirmationStore
{
    public function __construct(private readonly string $directory)
    {
    }

    public function state(): array
    {
        return json_decode((string) file_get_contents($this->directory.'/state.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    public function request(array $resources, int $timeout): array
    {
        return $this->update(function (array $state) use ($resources, $timeout): array {
            if ($state['status'] !== 'running') {
                throw new RuntimeException('任务已停止，不能请求 Schema 发布确认。');
            }
            $state['schema_confirmation'] = [
                'id' => bin2hex(random_bytes(32)), 'status' => 'pending',
                'expires_at' => gmdate('c', time() + $timeout), 'resources' => $resources,
            ];
            $state['stage'] = 'awaiting_schema_confirmation';
            $state['message'] = '数据结构变更需要确认，请检查后点击“确认变更并继续”。';
            return $state;
        });
    }

    public function approve(string $confirmationId, int $actor): array
    {
        return $this->update(static function (array $state) use ($confirmationId, $actor): array {
            $confirmation = $state['schema_confirmation'] ?? null;
            if ($state['status'] !== 'running' || $state['stage'] !== 'awaiting_schema_confirmation'
                || !is_array($confirmation) || !hash_equals($confirmation['id'], $confirmationId)
                || strtotime($confirmation['expires_at']) <= time()
                || strtotime($state['heartbeat_at'] ?? '') < time() - 60) {
                throw new RuntimeException('确认已失效或任务已停止，请刷新任务状态。');
            }
            if ($confirmation['status'] === 'approved') {
                return $state;
            }
            $state['schema_confirmation']['status'] = 'approved';
            $state['schema_confirmation']['approved_by'] = $actor;
            $state['schema_confirmation']['approved_via'] = $actor === 0 ? 'server_cli' : 'admin_session';
            $state['schema_confirmation']['approved_at'] = gmdate('c');
            $state['message'] = '已确认数据结构变更，正在继续执行。';
            return $state;
        }, true);
    }

    public function clear(): void
    {
        $this->update(static function (array $state): array {
            $state['schema_confirmation'] = null;
            return $state;
        });
    }

    /** 仅由已通过后台身份及任务操作权限校验的 HTTP 请求授予短期维护访问权。 */
    public function grantAccess(string $bearer, int $actor, int $expires): void
    {
        if ($bearer === '' || $expires <= time()) {
            throw new RuntimeException('当前会话不可用于更新确认。');
        }
        $this->update(function (array $state) use ($bearer, $actor, $expires): array {
            $path = $this->directory.'/confirmation-access.json';
            $access = is_file($path) ? json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR) : [];
            $access = array_filter($access, static fn (array $entry): bool => $entry['expires_at'] > time());
            $access[hash('sha256', $bearer)] = ['actor_id' => $actor, 'expires_at' => min($expires, time() + 3600)];
            $this->write($path, $access);
            return $state;
        });
    }

    public function authenticate(string $bearer): int
    {
        $path = $this->directory.'/confirmation-access.json';
        $access = is_file($path) ? json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR) : [];
        $entry = $bearer === '' ? null : ($access[hash('sha256', $bearer)] ?? null);
        if ($entry === null || $entry['expires_at'] <= time()) {
            throw new RuntimeException('维护期间仅允许本次更新已授权的会话查看和确认。');
        }
        return $entry['actor_id'];
    }

    private function update(callable $operation, bool $audit = false): array
    {
        $lock = fopen($this->directory.'/.state.lock', 'c+');
        $index = fopen(dirname($this->directory).'/.index.lock', 'c+');
        if ($lock === false || $index === false) {
            if (is_resource($lock)) {
                fclose($lock);
            }
            if (is_resource($index)) {
                fclose($index);
            }
            throw new RuntimeException('无法锁定任务确认记录。');
        }
        try {
            if (!flock($lock, LOCK_EX) || !flock($index, LOCK_EX)) {
                throw new RuntimeException('无法锁定任务确认记录。');
            }
            $before = $this->state();
            $state = $operation($before);
            $state['updated_at'] = gmdate('c');
            file_put_contents(dirname($this->directory).'/.index-dirty', '1');
            $this->write($this->directory.'/state.json', $state);
            if ($audit && ($before['schema_confirmation']['status'] ?? null) !== 'approved') {
                $event = array_intersect_key($state, array_flip(['task_id', 'type', 'stage', 'status', 'progress', 'message', 'request_id']));
                file_put_contents($this->directory.'/events.jsonl', json_encode($event + [
                    'created_at' => gmdate('c'), 'data' => ['schema_confirmation' => $state['schema_confirmation']],
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n", FILE_APPEND | LOCK_EX);
            }
            return $state;
        } finally {
            flock($index, LOCK_UN);
            fclose($index);
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function write(string $path, array $value): void
    {
        $temporary = $path.'.tmp-'.bin2hex(random_bytes(4));
        file_put_contents($temporary, json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), LOCK_EX);
        chmod($temporary, 0600);
        if (!rename($temporary, $path)) {
            throw new RuntimeException('无法保存任务确认记录。');
        }
    }
}
