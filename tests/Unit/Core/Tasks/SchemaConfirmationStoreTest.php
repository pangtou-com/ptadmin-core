<?php

declare(strict_types=1);

namespace PTAdmin\Core\Tests\Unit\Core\Tasks;

use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\TestCase;
use PTAdmin\Core\Tasks\SchemaConfirmationStore;
use PTAdmin\Core\Tasks\TaskStore;
use PTAdmin\Core\Updates\UpdateConfirmationEndpoint;

final class SchemaConfirmationStoreTest extends TestCase
{
    private string $root;
    private SchemaConfirmationStore $confirmations;
    private TaskStore $tasks;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/ptadmin-confirmation-'.bin2hex(random_bytes(6));
        $this->tasks = new TaskStore($this->root);
        $this->tasks->writeState('test-task', [
            'task_id' => 'test-task', 'type' => 'core.update', 'status' => 'running', 'stage' => 'sync_resources',
            'progress' => 80, 'heartbeat_at' => gmdate('c'), 'updated_at' => gmdate('c'),
        ]);
        $this->confirmations = new SchemaConfirmationStore($this->root.'/test-task');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->deleteDirectory($this->root);
    }

    public function testConfirmationIsBoundToCurrentRequestAndIdempotentWithAudit(): void
    {
        $request = $this->confirmations->request([['resource' => 'demo.article', 'risk' => 'destructive', 'changes' => []]], 30);
        $id = $request['schema_confirmation']['id'];
        $approved = $this->confirmations->approve($id, 7);
        self::assertSame('running', $approved['status']);
        self::assertSame(7, $approved['schema_confirmation']['approved_by']);
        self::assertSame($approved['schema_confirmation'], $this->confirmations->approve($id, 9)['schema_confirmation']);
        $lines = file($this->root.'/test-task/events.jsonl', FILE_IGNORE_NEW_LINES);
        self::assertCount(1, $lines);
        self::assertSame($id, json_decode($lines[0], true)['data']['schema_confirmation']['id']);
        self::assertSame('awaiting_schema_confirmation', $this->tasks->summaries()['test-task']['stage']);
    }

    public function testMaintenanceEndpointRestrictsTaskPathBearerAndExpiredOrStaleConfirmation(): void
    {
        $endpoint = new UpdateConfirmationEndpoint($this->confirmations, '/custom/api/tasks/test-task');
        $request = $this->confirmations->request([], 30);
        $this->confirmations->grantAccess('authorized-session', 7, time() + 60);
        $input = ['confirmation_id' => $request['schema_confirmation']['id']];
        self::assertNull($endpoint->handle('POST', '/custom/api/tasks/another/schema-confirmation', 'Bearer authorized-session', $input));
        self::assertNull($endpoint->handle('POST', '/custom/api/tasks/test-task/retry', 'Bearer authorized-session'));
        self::assertSame(403, $endpoint->handle('GET', '/custom/api/tasks/test-task', 'Bearer unknown')['status']);
        self::assertSame(409, $endpoint->handle('POST', '/custom/api/tasks/test-task/schema-confirmation', 'Bearer authorized-session', ['confirmation_id' => str_repeat('0', 64)])['status']);
        $stream = $endpoint->handle('GET', '/custom/api/tasks/test-task/stream', 'Bearer authorized-session');
        self::assertTrue($stream['stream']);
        self::assertSame($input['confirmation_id'], $stream['body']['data']['schema_confirmation']['id']);
        self::assertArrayNotHasKey('payload', $stream['body']['data']);
        self::assertArrayNotHasKey('confirmation-access', $stream['body']['data']);
        $approved = $endpoint->handle('POST', '/custom/api/tasks/test-task/schema-confirmation', 'Bearer authorized-session', $input);
        self::assertSame(200, $approved['status']);
        self::assertSame(7, $approved['body']['data']['schema_confirmation']['approved_by']);
        $this->tasks->updateState('test-task', static function (array $state): array {
            $state['heartbeat_at'] = gmdate('c', time() - 61);
            return $state;
        });
        self::assertSame(409, $endpoint->handle('POST', '/custom/api/tasks/test-task/schema-confirmation', 'Bearer authorized-session', $input)['status']);
        $this->confirmations->clear();
        self::assertSame(409, $endpoint->handle('POST', '/custom/api/tasks/test-task/schema-confirmation', 'Bearer authorized-session', $input)['status']);
    }

    public function testExpiredConfirmationAndStoppedTasksCannotBeApproved(): void
    {
        foreach (['expired', 'failed'] as $scenario) {
            $request = $this->confirmations->request([], $scenario === 'expired' ? -1 : 30);
            if ($scenario === 'failed') {
                $this->tasks->updateState('test-task', static fn (array $state): array => array_replace($state, ['status' => 'failed']));
            }
            try {
                $this->confirmations->approve($request['schema_confirmation']['id'], 7);
                self::fail('已过期或停止的任务不能批准');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('确认已失效或任务已停止', $error->getMessage());
            }
        }
    }
}
