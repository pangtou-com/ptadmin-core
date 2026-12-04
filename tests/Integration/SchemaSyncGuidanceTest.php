<?php

declare(strict_types=1);

namespace PTAdmin\Core\Tests\Integration;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PTAdmin\Addon\Catalog\AddonCatalog;
use PTAdmin\Addon\Lifecycle\LifecycleStore;
use PTAdmin\Core\Providers\PTAdminServiceProvider;
use PTAdmin\Schema\Meta\Models\Resource;
use PTAdmin\Schema\SchemaFile\SchemaFileSynchronizer;
use PTAdmin\Schema\SchemaFile\SchemaSourceDiscovery;

final class SchemaSyncGuidanceTest extends TestCase
{
    private string $root;

    protected function getPackageProviders($app): array
    {
        return [PTAdminServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $this->root = sys_get_temp_dir().'/ptadmin-sync-guidance-'.bin2hex(random_bytes(6));
        mkdir($this->root.'/storage/app/ptadmin/install', 0700, true);
        file_put_contents($this->root.'/storage/app/ptadmin/install/installed.json', json_encode([
            'status' => 'installed', 'core_version' => '0.14.4', 'web_prefix' => 'console',
        ], JSON_THROW_ON_ERROR));
        $app->useStoragePath($this->root.'/storage');
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $app['config']->set('cache.default', 'array');
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('a', 32)));
        $app['config']->set('ptadmin.addon.path', $this->root.'/addons');
        $app['config']->set('ptadmin.tasks.path', $this->root.'/tasks');
        $app['config']->set('ptadmin-schema.runtime.cache_path', $this->root.'/runtime.php');
        $app['config']->set('ptadmin.addon.require_signature', false);
        $app['config']->set('ptadmin.cloud.session_path', $this->root.'/cloud-session.json');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(SchemaSourceDiscovery::class, new SchemaSourceDiscovery(
            app(AddonCatalog::class),
            $this->root.'/app',
            $this->root.'/core',
            $this->root.'/addons',
        ));
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        (new Filesystem())->deleteDirectory($this->root);
    }

    public static function syncCommands(): array
    {
        return [
            'Core 统一同步' => ['ptadmin:sync', 'core'],
            '宿主统一同步' => ['ptadmin:sync', 'app'],
            '插件统一同步' => ['ptadmin:sync', 'addon'],
            'Schema 专项同步' => ['schema:sync', 'app'],
        ];
    }

    #[DataProvider('syncCommands')]
    public function testBlockedResourcesShowExecutableRecoveryCommands(string $command, string $owner): void
    {
        $directory = $owner === 'addon' ? $this->root.'/addons/demo/database/schemas' : $this->root.'/'.$owner;
        mkdir($directory, 0700, true);
        if ($owner === 'addon') {
            file_put_contents($this->root.'/addons/demo/manifest.json', json_encode(['code' => 'demo', 'version' => '1.0.0'], JSON_THROW_ON_ERROR));
            app(LifecycleStore::class)->transition('demo', 'active');
        }
        foreach (['guarded', 'destructive'] as $name) {
            $this->writeSchema($directory, $name);
        }
        // domain 资源的表结构由宿主迁移负责，显式发布只更新 Schema 定义。
        Schema::create('demo_destructive', static function (Blueprint $table): void {
            $table->id();
            $table->string('title')->nullable()->comment('标题');
            $table->string('obsolete')->nullable()->comment('旧字段');
        });
        $sources = app(SchemaSourceDiscovery::class);
        app(SchemaFileSynchronizer::class)->sync($sources->discover(), false, false);
        foreach (['guarded', 'destructive'] as $name) {
            DB::table('demo_'.$name)->insert(['title' => '保留记录', 'obsolete' => '原字段数据']);
            $this->writeSchema($directory, $name, changed: true);
        }
        $activeVersions = Resource::query()->pluck('active_version_id', 'resource_key')->all();

        self::assertSame(1, Artisan::call($command));
        $output = Artisan::output();
        self::assertStringContainsString('已保留为草稿', $output);
        self::assertStringContainsString('待处理资源', $output);
        self::assertStringContainsString('处理步骤', $output);
        self::assertStringContainsString('需确认 (guarded)', $output);
        self::assertStringContainsString('破坏性变更 (destructive)', $output);
        self::assertStringContainsString($directory.'/demo.guarded.schema.json', $output);
        self::assertStringContainsString($directory.'/demo.destructive.schema.json', $output);
        self::assertStringContainsString('备份数据库', $output);
        self::assertStringContainsString('处理完成后重新同步', $output);
        self::assertMatchesRegularExpression('/^\s+php artisan '.preg_quote($command, '/').'\s*$/m', $output);
        self::assertStringNotContainsString('php artisan schema:publish demo.guarded --force', $output);
        self::assertTrue(Schema::hasColumn('demo_destructive', 'obsolete'));
        foreach ($activeVersions as $resource => $version) {
            self::assertEquals($version, Resource::query()->where('resource_key', $resource)->value('active_version_id'));
        }
        self::assertSame(2, Resource::query()->whereHas('versions', static fn ($query) => $query->where('status', 'draft'))->count());

        // 执行实际输出的命令，验证指引能完成发布并恢复同步。
        preg_match_all('/php artisan (schema:publish demo\.(?:guarded|destructive)(?: --force)?)/', $output, $matches);
        self::assertSame(['schema:publish demo.destructive --force', 'schema:publish demo.guarded'], $matches[1]);
        self::assertSame(1, Artisan::call('schema:publish demo.destructive'));
        self::assertTrue(Schema::hasColumn('demo_destructive', 'obsolete'));
        foreach ($matches[1] as $publishCommand) {
            self::assertSame(0, Artisan::call($publishCommand), Artisan::output());
        }
        self::assertTrue(Schema::hasColumn('demo_destructive', 'obsolete'));
        $resource = Resource::query()->where('resource_key', 'demo.destructive')->firstOrFail();
        $activeSchema = $resource->versions()->where('status', 'active')->firstOrFail()->schema_json;
        self::assertNotContains('obsolete', array_column($activeSchema['fields'], 'name'));
        self::assertSame('保留记录', DB::table('demo_destructive')->value('title'));
        self::assertSame('原字段数据', DB::table('demo_guarded')->value('obsolete'));
        self::assertSame(0, Artisan::call($command), Artisan::output());
        self::assertStringNotContainsString('schema:publish', Artisan::output());
    }

    public function testInvalidSchemaDoesNotRecommendForcedPublication(): void
    {
        mkdir($this->root.'/core', 0700, true);
        file_put_contents($this->root.'/core/demo.invalid.schema.json', '{invalid');
        self::assertSame(1, Artisan::call('ptadmin:sync'));
        self::assertStringContainsString('demo.invalid.schema.json', Artisan::output());
        self::assertStringNotContainsString('schema:publish', Artisan::output());
    }

    public static function confirmationScenarios(): array
    {
        return ['确认后继续' => [false], '源码变化使确认失效' => [true]];
    }

    #[DataProvider('confirmationScenarios')]
    public function testRunningTaskWaitsForApprovalAndContinuesWithoutRestart(bool $changeSource): void
    {
        config(['ptadmin.tasks.schema_confirmation_timeout' => 5]);
        $directory = $this->root.'/core';
        mkdir($directory, 0700, true);
        $this->writeSchema($directory, 'guarded');
        app(SchemaFileSynchronizer::class)->sync(app(SchemaSourceDiscovery::class)->discover(), false, false);
        $this->writeSchema($directory, 'guarded', changed: true);
        $tasks = app(\PTAdmin\Core\Tasks\TaskManager::class);
        $task = $tasks->create('core.update', ['official' => true]);
        $tasks->start($task['task_id']);
        $store = app(\PTAdmin\Core\Tasks\TaskStore::class);
        $worker = new \Symfony\Component\Process\Process([PHP_BINARY, __DIR__.'/../Fixtures/schema-confirmation-worker.php', $store->taskDirectory($task['task_id']),
            $changeSource ? 'change-source' : 'approve', $directory.'/demo.guarded.schema.json']);
        $worker->start();
        try {
            $exit = app(\PTAdmin\Core\Tasks\TaskSchemaConfirmation::class)->run($task['task_id'], static fn (): int => Artisan::call('ptadmin:sync'));
            self::assertSame($changeSource ? 1 : 0, $exit, Artisan::output());
            self::assertSame(0, $worker->wait(), $worker->getErrorOutput());
            $observed = json_decode(file_get_contents($store->taskDirectory($task['task_id']).'/observed.json'), true);
            self::assertSame('awaiting_schema_confirmation', $observed['stage']);
            self::assertSame('running', $observed['status']);
            self::assertSame('demo.guarded', $observed['schema_confirmation']['resources'][0]['resource']);
            self::assertSame(1, $tasks->get($task['task_id'])['attempt']);
            self::assertNull($tasks->get($task['task_id'])['schema_confirmation']);
            $resource = Resource::query()->where('resource_key', 'demo.guarded')->firstOrFail();
            self::assertSame(!$changeSource, $resource->versions()->where('status', 'active')->firstOrFail()->schema_json['fields'][0]['required'] ?? false);
            if (!$changeSource) {
                $tasks->succeed($task['task_id']);
                self::assertSame('succeeded', $tasks->get($task['task_id'])['status']);
            }
        } finally {
            $worker->stop();
        }
    }

    public function testProtectedFieldDeletionShowsValidationReasonInsteadOfForceCommand(): void
    {
        $directory = $this->root.'/core';
        mkdir($directory, 0700, true);
        $this->writeSchema($directory, 'guarded');
        app(SchemaFileSynchronizer::class)->sync(app(SchemaSourceDiscovery::class)->discover(), false, false);
        $path = $directory.'/demo.guarded.schema.json';
        $definition = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        array_pop($definition['schema']['fields']);
        file_put_contents($path, json_encode($definition, JSON_THROW_ON_ERROR));

        foreach (['ptadmin:sync', 'schema:publish demo.guarded --force'] as $command) {
            self::assertSame(1, Artisan::call($command));
            $output = Artisan::output();
            self::assertStringContainsString('校验问题', $output);
            self::assertStringContainsString('资源：demo.guarded', $output);
            self::assertStringContainsString('fields.obsolete', $output);
            self::assertStringContainsString('系统或代码来源字段不能通过模型发布删除。', $output);
            self::assertStringNotContainsString('php artisan schema:publish', $output);
            self::assertTrue(Schema::hasColumn('demo_guarded', 'obsolete'));
        }
    }

    public function testInternalSyncPersistsSafeStructuredValidationDiagnostic(): void
    {
        $directory = $this->root.'/core';
        mkdir($directory, 0700, true);
        $this->writeSchema($directory, 'guarded');
        app(SchemaFileSynchronizer::class)->sync(app(SchemaSourceDiscovery::class)->discover(), false, false);
        $path = $directory.'/demo.guarded.schema.json';
        $definition = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        array_pop($definition['schema']['fields']);
        file_put_contents($path, json_encode($definition, JSON_THROW_ON_ERROR));
        $tasks = app(\PTAdmin\Core\Tasks\TaskManager::class);
        $task = $tasks->create('core.update', ['official' => true]);
        $tasks->start($task['task_id']);
        $previous = getenv('PTADMIN_UPDATE_COORDINATOR');
        putenv('PTADMIN_UPDATE_COORDINATOR=1');
        try {
            self::assertSame(1, Artisan::call('ptadmin:sync', ['--task-id' => $task['task_id']]));
        } finally {
            putenv($previous === false ? 'PTADMIN_UPDATE_COORDINATOR' : 'PTADMIN_UPDATE_COORDINATOR='.$previous);
        }
        $diagnostic = \PTAdmin\Core\Updates\UpdateFiles::read(app(\PTAdmin\Core\Tasks\TaskStore::class)->taskDirectory($task['task_id']).'/sync-diagnostic.json');
        self::assertStringContainsString('demo.guarded', $diagnostic['message']);
        self::assertStringContainsString('fields.obsolete', $diagnostic['message']);
        self::assertStringContainsString('系统或代码来源字段不能通过模型发布删除', $diagnostic['message']);
        $safe = \PTAdmin\Schema\Console\SchemaSyncOutput::diagnostic(new \PTAdmin\Schema\Contract\SchemaError(
            'invalid_schema_change', 'raw secret', ['resource_key' => 'demo.test'],
            [['path' => 'fields.title', 'message' => 'token=private-value 校验失败']],
        ));
        self::assertStringNotContainsString('private-value', $safe['message']);
        self::assertStringNotContainsString('raw secret', $safe['message']);
    }

    public function testUnchangedFilesAndExistingPresetsUseOneScopedRead(): void
    {
        $sync = app(SchemaFileSynchronizer::class);
        foreach ([10, 100] as $size) {
            $directory = $this->root.'/resync'.$size;
            mkdir($directory, 0700, true);
            $files = [];
            foreach (range(1, $size) as $i) {
                $name = 'resync_'.$size.'_'.$i;
                $this->writeSchema($directory, $name);
                if ($i % 2 === 0) {
                    $path = $directory.'/demo.'.$name.'.schema.json';
                    $body = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
                    unset($body['table_name']);
                    file_put_contents($path, json_encode($body, JSON_THROW_ON_ERROR));
                }
                $files[] = ['path' => $directory.'/demo.'.$name.'.schema.json', 'relative_path' => $name,
                    'owner_type' => 'app', 'owner_code' => 'host', 'source' => 'app'];
            }
            $drafts = $sync->sync($files, true, false);
            DB::enableQueryLog();
            DB::flushQueryLog();
            self::assertSame($drafts, $sync->sync($files, true, false));
            self::assertCount(1, DB::getQueryLog());
            DB::disableQueryLog();
            $created = $sync->sync($files, false, false);
            self::assertSame(['published'], array_values(array_unique(array_column($created, 'status'))));
            DB::enableQueryLog();
            DB::flushQueryLog();
            try {
                $result = $sync->sync($files, false, false);
                self::assertCount(1, DB::getQueryLog());
                self::assertSame(0, $sync->syncCustomPresets($files));
                self::assertCount(2, DB::getQueryLog());
            } finally {
                DB::disableQueryLog();
            }
            self::assertSame(['unchanged'], array_values(array_unique(array_column($result, 'status'))));
            self::assertSame(array_column($created, 'checksum'), array_column($result, 'checksum'));
        }
    }

    public function testConfirmedDraftBatchValidationHasConstantQueryCount(): void
    {
        $synchronizer = app(SchemaFileSynchronizer::class);
        $validate = new \ReflectionMethod($synchronizer, 'assertConfirmedDrafts');
        $counts = [];
        foreach ([10, 100] as $size) {
            $directory = $this->root.'/batch-'.$size;
            mkdir($directory, 0700, true);
            for ($index = 0; $index < $size; $index++) {
                $this->writeSchema($directory, 'batch_'.$size.'_'.$index);
            }
            $files = array_map(static fn (string $path): array => [
                'path' => $path, 'relative_path' => basename($path),
                'owner_type' => 'core', 'owner_code' => 'core', 'source' => 'code',
            ], glob($directory.'/*.schema.json'));
            $results = $synchronizer->sync($files, true, false);
            self::assertCount($size, $results);
            $confirmations = array_map(static function (array $result) use ($directory): array {
                $path = $directory.'/'.$result['resource'].'.schema.json';
                return $result + ['path' => $path, 'source_sha256' => hash_file('sha256', $path)];
            }, $results);
            $connection = DB::connection();
            $connection->flushQueryLog();
            $connection->enableQueryLog();
            try {
                $validate->invoke($synchronizer, $confirmations);
                $counts[$size] = count($connection->getQueryLog());
            } finally {
                $connection->disableQueryLog();
            }
            // 每条资源都有独立草稿；篡改末条 checksum 仍须被整批校验发现。
            $confirmations[$size - 1]['checksum'] = str_repeat('0', 64);
            try {
                $validate->invoke($synchronizer, $confirmations);
                self::fail('末条资源草稿变化后不应继续发布。');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString($confirmations[$size - 1]['resource'], $error->getMessage());
            }
        }
        self::assertSame([10 => 2, 100 => 2], $counts);
    }

    public function testUnconfirmedTaskTimesOutWithoutPublishingItsDraft(): void
    {
        config(['ptadmin.tasks.schema_confirmation_timeout' => 0]);
        $directory = $this->root.'/core';
        mkdir($directory, 0700, true);
        $this->writeSchema($directory, 'guarded');
        app(SchemaFileSynchronizer::class)->sync(app(SchemaSourceDiscovery::class)->discover(), false, false);
        $resource = Resource::query()->where('resource_key', 'demo.guarded')->firstOrFail();
        $active = $resource->active_version_id;
        $this->writeSchema($directory, 'guarded', changed: true);
        $tasks = app(\PTAdmin\Core\Tasks\TaskManager::class);
        $task = $tasks->create('addon.update', ['code' => 'demo']);
        $tasks->start($task['task_id']);
        self::assertSame(1, app(\PTAdmin\Core\Tasks\TaskSchemaConfirmation::class)->run($task['task_id'], static fn (): int => Artisan::call('ptadmin:sync')));
        self::assertStringContainsString('等待 Schema 变更确认超时', Artisan::output());
        self::assertSame($active, $resource->fresh()->active_version_id);
        self::assertNull($tasks->get($task['task_id'])['schema_confirmation']);
    }

    private function writeSchema(string $directory, string $name, bool $changed = false): void
    {
        $fields = [['name' => 'title', 'type' => 'string', 'label' => '标题', 'required' => $changed && $name === 'guarded']];
        if (!$changed || $name !== 'destructive') {
            $fields[] = ['name' => 'obsolete', 'type' => 'string', 'label' => '旧字段'];
        }
        file_put_contents($directory.'/demo.'.$name.'.schema.json', json_encode([
            'resource' => 'demo.'.$name,
            'table_name' => 'demo_'.$name,
            'migration_owner' => $name === 'destructive' ? 'domain' : 'schema',
            'schema' => ['name' => $name, 'title' => '同步指引测试', 'fields' => $fields],
        ], JSON_THROW_ON_ERROR));
    }
}
