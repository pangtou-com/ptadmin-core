<?php

declare(strict_types=1);

namespace PTAdmin\Core\Tests\Integration;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\TestCase;
use PTAdmin\Core\Config\ConfigService;
use PTAdmin\Core\Providers\PTAdminServiceProvider;

final class ConfigCacheTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [PTAdminServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('auth.guards.ptadmin', ['driver' => 'ptadmin-session']);
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $app['config']->set('cache.default', 'array');
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('x', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['2026_09_15_000005_create_ptadmin_config_tables.php', '2026_09_21_000001_add_config_revision.php',
            '2026_09_21_000002_add_config_definition_metadata.php', '2026_09_30_000001_add_config_definition_icon.php'] as $file) {
            (require __DIR__.'/../../database/migrations/'.$file)->up();
        }
        app(ConfigService::class)->syncDefinition([
            'owner_type' => 'addon', 'owner_code' => 'test', 'config_key' => 'options', 'group_code' => 'addon', 'title' => '配置',
            'schema' => ['name' => 'options', 'fields' => [
                ['name' => 'label', 'type' => 'string', 'default' => '默认值'],
                ['name' => 'secret', 'type' => 'string', 'extensions' => ['secret' => ['storage_mode' => 'encrypted', 'readable' => false]]],
            ]],
        ]);
    }

    public function testProtectionChangesReadStoredOverridesOncePerBatchOfFields(): void
    {
        $configs = app(ConfigService::class);
        foreach ([10, 100] as $size) {
            $key = 'options'.$size;
            $fields = [['name' => 'label', 'type' => 'string']];
            foreach (range(1, $size) as $index) {
                $fields[] = ['name' => 'credential'.$index, 'type' => 'string'];
            }
            $definition = ['owner_type' => 'addon', 'owner_code' => 'test', 'config_key' => $key,
                'group_code' => 'addon', 'title' => '配置', 'schema' => ['name' => $key, 'fields' => $fields]];
            $configs->syncDefinition($definition);
            $configs->put('addon', 'test', $key, ['label' => '已有值']);
            foreach (range(1, $size) as $index) {
                $definition['schema']['fields'][$index]['extensions']['secret'] = ['storage_mode' => 'encrypted', 'readable' => false];
            }
            DB::flushQueryLog();
            DB::enableQueryLog();
            $configs->syncDefinition($definition);
            $queries = DB::getQueryLog();
            DB::disableQueryLog();
            self::assertCount(1, array_filter($queries, static fn ($query) => str_contains($query['query'], 'ptadmin_config_values')));
            self::assertSame('已有值', $configs->get('addon', 'test', $key)['effective_values']['label']);
        }
    }

    public function testOwnerDeclarationsShareReadsAndRollbackProtectionChanges(): void
    {
        $configs = app(ConfigService::class);
        foreach ([10, 100] as $size) {
            $inputs = [];
            foreach (range(1, $size) as $i) {
                $key = 'config_'.$i;
                $inputs[] = ['config_key' => $key, 'group_code' => 'addon', 'title' => $key,
                    'schema' => ['name' => $key, 'fields' => [['name' => 'label', 'type' => 'string']]]];
            }
            $owner = 'test'.$size;
            foreach (['create', 'unchanged', 'rename'] as $pass) {
                if ($pass === 'rename') {
                    foreach ($inputs as &$input) {
                        $input['title'] .= ' changed';
                    }
                    unset($input);
                }
                DB::enableQueryLog();
                DB::flushQueryLog();
                $rows = $configs->syncDefinitions('addon', $owner, $inputs);
                $sql = array_column(DB::getQueryLog(), 'query');
                DB::disableQueryLog();
                self::assertCount($size, $rows);
                self::assertSame($inputs[$size - 1]['title'], $rows[$key]['title']);
                self::assertCount($pass === 'create' ? 2 : 1, array_filter($sql, static fn ($q) => str_starts_with($q, 'select')));
                self::assertLessThanOrEqual($pass === 'create' ? 4 : 3, count($sql));
            }
            $configs->put('addon', $owner, $key, ['label' => 'protected']);
            $inputs[0]['title'] = 'rollback';
            $inputs[$size - 1]['schema']['fields'][0]['extensions']['secret'] = ['storage_mode' => 'encrypted', 'readable' => false];
            try {
                $configs->syncDefinitions('addon', $owner, $inputs);
                self::fail('已保存的明文需要迁移');
            } catch (\PTAdmin\Core\Config\ConfigException $error) {
                self::assertStringContainsString('migration', $error->getMessage());
            }
            self::assertSame('config_1 changed', $configs->definitions(['owner_code' => $owner, 'config_key' => 'config_1'])[0]['title']);
        }
    }

    public function testDatabaseCacheInvalidatesRemovedDefinitionsInBatchesOnlyAfterCommit(): void
    {
        \Illuminate\Support\Facades\Schema::create('cache', static function ($table): void {
            $table->string('key')->primary();
            $table->text('value');
            $table->integer('expiration');
        });
        config(['cache.default' => 'database', 'cache.stores.database' => ['driver' => 'database', 'table' => 'cache']]);
        $service = app(ConfigService::class);
        foreach ([10, 100] as $size) {
            $inputs = [];
            foreach (range(1, $size) as $i) {
                $inputs[] = ['config_key' => 'item'.$i, 'group_code' => 'addon', 'title' => '配置',
                    'schema' => ['name' => 'item'.$i, 'fields' => [['name' => 'label', 'type' => 'string']]]];
            }
            $owner = 'owner'.$size;
            $service->syncDefinitions('addon', $owner, $inputs);
            $service->get('addon', $owner, 'item1');
            DB::beginTransaction();
            try {
                self::assertSame($size, $service->deactivateMissingDefinitions('addon', $owner, []));
            } finally {
                DB::rollBack();
            }
            self::assertTrue($service->get('addon', $owner, 'item1')['definition']['status']);
            DB::enableQueryLog();
            DB::flushQueryLog();
            self::assertSame($size, $service->deactivateMissingDefinitions('addon', $owner, []));
            $queries = DB::getQueryLog();
            DB::disableQueryLog();
            self::assertCount($size === 100 ? 4 : 3, $queries);
            try {
                $service->get('addon', $owner, 'item1');
                self::fail('停用后必须失效已缓存定义');
            } catch (\PTAdmin\Core\Config\ConfigException $error) {
                self::assertSame('config_not_found', $error->errorCode);
            }
        }
    }

    public function testMissingValueIsCachedAndFirstSaveInvalidatesIt(): void
    {
        Cache::flush();
        DB::enableQueryLog();
        for ($index = 0; $index < 100; $index++) {
            $result = app(ConfigService::class)->get('addon', 'test', 'options');
            self::assertSame('默认值', $result['effective_values']['label']);
            self::assertSame(0, $result['revision']);
            self::assertSame([], $result['overrides']);
            self::assertNull($result['updated_at']);
        }
        self::assertCount(1, array_filter(DB::getQueryLog(), static fn (array $q): bool => str_contains($q['query'], 'ptadmin_config_values')));
        $configs = app(ConfigService::class);
        $configs->put('addon', 'test', 'options', ['label' => '已保存', 'secret' => 'private-value'], expectedRevision: 0);
        $result = $configs->get('addon', 'test', 'options');
        self::assertSame('已保存', $result['effective_values']['label']);
        self::assertSame(1, $result['revision']);
        self::assertArrayNotHasKey('secret', $result['effective_values']);
        self::assertStringNotContainsString('private-value', json_encode($result));
        self::assertSame('private-value', $configs->secretValue('options.secret', 'addon', 'test'));
    }

    public function testUncommittedValuesNeverEscapeRollback(): void
    {
        $configs = app(ConfigService::class);
        self::assertSame('默认值', $configs->get('addon', 'test', 'options')['effective_values']['label']);
        DB::beginTransaction();
        try {
            $configs->put('addon', 'test', 'options', ['label' => '未提交']);
            self::assertSame('未提交', $configs->get('addon', 'test', 'options')['effective_values']['label']);
        } finally {
            DB::rollBack();
        }
        self::assertSame('默认值', $configs->get('addon', 'test', 'options')['effective_values']['label']);
        self::assertSame(0, $configs->get('addon', 'test', 'options')['revision']);
        DB::transaction(fn () => $configs->put('addon', 'test', 'options', ['label' => '已提交']));
        self::assertSame('已提交', $configs->get('addon', 'test', 'options')['effective_values']['label']);
    }
}
