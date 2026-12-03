<?php

declare(strict_types=1);

namespace PTAdmin\Core\Tests\Integration;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PTAdmin\Admin\Models\Admin;
use PTAdmin\Admin\Navigation\MenuSynchronizer;
use PTAdmin\Admin\Schema\AdminRuntimeHook;
use PTAdmin\Core\Install\InitialAdministratorPermissions;
use PTAdmin\Core\Providers\PTAdminServiceProvider;
use PTAdmin\Schema\Contracts\SchemaSubjectContextInterface;
use PTAdmin\Schema\Runtime\RuntimeEngine;
use PTAdmin\Schema\SchemaFile\SchemaFileSynchronizer;
use PTAdmin\Schema\SchemaFile\SchemaSourceDiscovery;

final class AdminAuthorizationQueryTest extends TestCase
{
    private string $storage;

    protected function getPackageProviders($app): array { return [PTAdminServiceProvider::class]; }

    protected function defineEnvironment($app): void
    {
        $this->storage = sys_get_temp_dir().'/ptadmin-auth-query-'.bin2hex(random_bytes(6));
        $app->useStoragePath($this->storage);
        $app['config']->set('auth.guards.ptadmin', ['driver' => 'ptadmin-session']);
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $app['config']->set('ptadmin.addon.path', $this->storage.'/addons');
        $app['config']->set('cache.default', 'array');
        mkdir($this->storage.'/app/ptadmin/install', 0700, true);
        file_put_contents($this->storage.'/app/ptadmin/install/installed.json', json_encode(['status' => 'installed', 'core_version' => '0.16.0', 'web_prefix' => 'test']));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        app(MenuSynchronizer::class)->syncCore();
        app(SchemaFileSynchronizer::class)->sync(app(SchemaSourceDiscovery::class)->discoverCore());
        $admin = Admin::query()->forceCreate(['username' => 'query-owner', 'password' => 'unused', 'status' => true, 'is_founder' => true]);
        app(InitialAdministratorPermissions::class)->grant($admin);
        app(SchemaSubjectContextInterface::class)->set($admin);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        (new Filesystem())->deleteDirectory($this->storage);
    }

    public static function resources(): iterable
    {
        yield '管理员及角色授权' => ['admin.admin_users'];
        yield '角色授权' => ['admin.admin_roles'];
        yield '登录记录关联账号' => ['admin.login_logs'];
        yield '操作记录关联账号' => ['admin.operation_records'];
    }

    #[DataProvider('resources')]
    public function testListQueriesDoNotGrowWithRecordCount(string $resource): void
    {
        $counts = [];
        foreach ([10, 100] as $size) {
            $expected = $this->seedRows($resource, $size);
            $this->app->forgetInstance(AdminRuntimeHook::class);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $result = app(RuntimeEngine::class)->list(['resource' => $resource, 'limit' => 100,
                'server_constraint' => ['field' => 'id', 'operator' => 'in', 'value' => array_keys($expected)]]);
            json_encode($result, JSON_THROW_ON_ERROR);
            $counts[$size] = count(DB::getQueryLog());
            DB::disableQueryLog();
            self::assertSame($size, $result['total']);
            self::assertCount($size, $result['results']);
            foreach ($result['results'] as $row) {
                $data = $expected[$row['id']];
                if ($resource === 'admin.admin_users') {
                    self::assertArrayNotHasKey('password', $row);
                    self::assertSame([$data['role_id']], $row['role_ids']);
                    self::assertSame($data['role_name'], $row['role_names']);
                }
                if (in_array($resource, ['admin.admin_users', 'admin.admin_roles'], true)) {
                    self::assertCount(1, $row['permissions']);
                    self::assertSame($data['permission'], $row['permissions'][0]['resource_key']);
                    self::assertSame(['read'], $row['permissions'][0]['abilities']);
                } else {
                    self::assertSame($data['nickname'], $row['admin_name']);
                }
            }
            $detail = app(RuntimeEngine::class)->detail(['resource' => $resource, 'id' => array_key_first($expected)]);
            $first = collect($result['results'])->firstWhere('id', array_key_first($expected));
            foreach (['role_ids', 'role_names', 'permissions', 'admin_name'] as $field) {
                if (array_key_exists($field, $first)) {
                    self::assertSame($first[$field], $detail['item'][$field]);
                }
            }
        }
        fwrite(STDERR, $resource.' Q10='.$counts[10].' Q100='.$counts[100].PHP_EOL);
        self::assertSame($counts[10], $counts[100]);
    }

    public function testLegacyMetadataIsMigratedOnceAndCurrentFieldsTakePrecedence(): void
    {
        $resourceId = DB::table('admin_resources')->insertGetId(['resource_key' => 'legacy.permission', 'title' => '旧映射', 'status' => true,
            'meta_json' => json_encode(['resource_key' => 'example.target', 'abilities' => ['read'], 'scopes' => ['all']]),
            'created_at' => now(), 'updated_at' => now()]);
        $admin = Admin::query()->forceCreate(['username' => 'legacy-reader', 'password' => 'unused', 'status' => true]);
        DB::table('admin_grants')->insert(['subject_type' => 'admin', 'subject_id' => (string) $admin->id, 'resource_id' => $resourceId,
            'effect' => 'allow', 'abilities_json' => '["read"]', 'scope_type' => 'all', 'created_at' => now(), 'updated_at' => now()]);
        $navigationIds = [];
        foreach ([null, ''] as $index => $icon) {
            $navigationIds[] = DB::table('admin_menus')->insertGetId(['resource_key' => 'legacy.menu-'.$index,
                'title' => '旧导航', 'type' => 'schema', 'icon' => $icon,
                'meta_json' => json_encode(['resource_key' => 'old.target', 'target_resource_key' => 'current.target', 'icon' => 'old-icon', 'permission_keys' => ['legacy.permission']]),
                'created_at' => now(), 'updated_at' => now()]);
        }
        $authorization = app(\PTAdmin\Admin\Auth\AuthorizationService::class);
        self::assertFalse($authorization->allows($admin, 'read', 'example.target'));
        $migration = require dirname(__DIR__, 2).'/database/migrations/2026_12_03_100001_normalize_authorization_metadata.php';
        $migration->up();
        $migration->up();
        self::assertTrue($authorization->allows($admin, 'read', 'example.target'));
        $meta = json_decode(DB::table('admin_resources')->where('id', $resourceId)->value('meta_json'), true);
        self::assertArrayNotHasKey('resource_key', $meta);
        self::assertSame('example.target', $meta['target_resource_key']);
        foreach ($navigationIds as $index => $id) {
            $row = DB::table('admin_menus')->where('id', $id)->first();
            $meta = json_decode($row->meta_json, true);
            self::assertSame('current.target', $meta['target_resource_key']);
            self::assertSame(['legacy.permission'], $meta['permission_keys']);
            self::assertArrayNotHasKey('resource_key', $meta);
            self::assertArrayNotHasKey('icon', $meta);
            self::assertSame($index === 0 ? 'old-icon' : '', $row->icon);
        }
    }

    public function testLegacyMetadataMigrationRollsBackBothTablesOnInvalidJson(): void
    {
        $original = json_encode(['resource_key' => 'example.target', 'abilities' => ['read']]);
        $id = DB::table('admin_resources')->insertGetId(['resource_key' => 'legacy.rollback', 'title' => '旧映射', 'meta_json' => $original,
            'created_at' => now(), 'updated_at' => now()]);
        DB::table('admin_menus')->insert(['resource_key' => 'broken.menu', 'title' => '无效数据', 'type' => 'schema',
            'meta_json' => 'broken-json', 'created_at' => now(), 'updated_at' => now()]);
        $migration = require dirname(__DIR__, 2).'/database/migrations/2026_12_03_100001_normalize_authorization_metadata.php';
        try {
            $migration->up();
            self::fail('无效元数据必须回滚整个迁移。');
        } catch (\JsonException) {
            self::assertSame($original, DB::table('admin_resources')->where('id', $id)->value('meta_json'));
        }
    }

    public function testMultipleOperatorSearchTermsUseOneAccountQuery(): void
    {
        $this->seedRows('admin.operation_records', 10);
        $counts = [];
        foreach ([['query-10-1'], ['query-10', '账号10-1']] as $keywords) {
            $this->app->forgetInstance(AdminRuntimeHook::class);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $result = app(RuntimeEngine::class)->list(['resource' => 'admin.operation_records', 'limit' => 100,
                'filters' => array_map(static fn (string $keyword): array => ['field' => 'operator_keyword', 'operator' => 'contains', 'value' => $keyword], $keywords)]);
            $counts[] = count(DB::getQueryLog());
            DB::disableQueryLog();
            self::assertCount(2, $result['results']);
            self::assertEqualsCanonicalizing(['账号10-1', '账号10-10'], array_column($result['results'], 'admin_name'));
        }
        self::assertSame($counts[0], $counts[1]);
    }

    public function testBatchOutputPreservesDeletedRelationsAndMissingAccountFallbacks(): void
    {
        $expected = $this->seedRows('admin.login_logs', 10);
        $logId = array_key_first($expected);
        $log = DB::table('admin_login_logs')->where('id', $logId)->first();
        $roleId = $expected[$logId]['role_id'];
        DB::table('admin_roles')->where('id', $roleId)->update(['deleted_at' => now()]);
        $runtime = app(RuntimeEngine::class);
        $detail = $runtime->detail(['resource' => 'admin.admin_users', 'id' => $log->admin_id]);
        self::assertSame([$roleId], $detail['item']['role_ids']);
        self::assertSame('', $detail['item']['role_names']);
        DB::table('admin_roles')->where('id', $roleId)->delete();
        $detail = $runtime->detail(['resource' => 'admin.admin_users', 'id' => $log->admin_id]);
        self::assertSame([$roleId], $detail['item']['role_ids']);
        self::assertSame('', $detail['item']['role_names']);
        DB::table('admins')->where('id', $log->admin_id)->update(['nickname' => '']);
        $detail = $runtime->detail(['resource' => 'admin.login_logs', 'id' => $logId]);
        self::assertSame($log->username, $detail['item']['admin_name']);
        DB::table('admins')->where('id', $log->admin_id)->delete();
        $detail = $runtime->detail(['resource' => 'admin.login_logs', 'id' => $logId]);
        self::assertSame($log->username, $detail['item']['admin_name']);
    }


    public function testMetadataMigrationAcceptsNullAndRejectsNonObjectsWithRecordContext(): void
    {
        $id = DB::table('admin_resources')->insertGetId(['resource_key' => 'empty.meta', 'title' => '空元数据', 'meta_json' => 'null', 'created_at' => now(), 'updated_at' => now()]);
        $migration = require dirname(__DIR__, 2).'/database/migrations/2026_12_03_100001_normalize_authorization_metadata.php';
        $migration->up();
        self::assertSame('null', DB::table('admin_resources')->where('id', $id)->value('meta_json'));
        foreach (['42', '[1]', '"text"', 'broken'] as $invalid) {
            DB::table('admin_resources')->where('id', $id)->update(['meta_json' => $invalid]);
            try {
                $migration->up();
                self::fail('非对象元数据应报告记录位置。');
            } catch (\JsonException $error) {
                self::assertStringContainsString('admin_resources #'.$id, $error->getMessage());
            }
        }
    }

    public function testRoleSourcesUseOneBatchForTenAndOneHundredDistinctRoles(): void
    {
        $subject = app(SchemaSubjectContextInterface::class)->get();
        $token = app(\PTAdmin\Core\Auth\Session\SessionManager::class)->issue(Admin::class, $subject->id, 'admin')->toArray()['access_token'];
        $counts = [];
        foreach ([10, 100] as $size) {
            $expected = $this->seedRows('admin.admin_roles', $size);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $response = $this->withToken($token)->postJson('/ptadmin/authorization/roles', ['ids' => array_keys($expected)]);
            $response->getContent();
            $counts[$size] = count(DB::getQueryLog());
            DB::disableQueryLog();
            $response->assertOk()->assertJsonPath('data.incomplete', false)->assertJsonCount($size, 'data.roles');
            foreach ($response->json('data.roles') as $role) {
                self::assertSame($expected[$role['id']]['role_name'], $role['name']);
                self::assertTrue($role['enabled']);
                self::assertSame($expected[$role['id']]['permission'], $role['permissions'][0]['resource_key']);
            }
        }
        fwrite(STDERR, 'Role sources HTTP Q10='.$counts[10].' Q100='.$counts[100].PHP_EOL);
        self::assertSame($counts[10], $counts[100]);
    }

    public function testRoleSourcesRequireViewAndRespectPartialVisibilityAndDeletedRoles(): void
    {
        $expected = $this->seedRows('admin.admin_roles', 10);
        $ids = array_keys($expected);
        $subject = app(SchemaSubjectContextInterface::class)->get();
        DB::table('admin_grants')->where('subject_type', 'admin')->where('subject_id', (string) $subject->id)->delete();
        $permissionId = DB::table('admin_resources')->where('resource_key', 'admin.roles')->value('id');
        DB::table('admin_grants')->insert(['subject_type' => 'admin', 'subject_id' => (string) $subject->id,
            'resource_id' => $permissionId, 'effect' => 'allow', 'abilities_json' => '["view"]', 'scope_type' => 'all', 'created_at' => now(), 'updated_at' => now()]);
        $token = app(\PTAdmin\Core\Auth\Session\SessionManager::class)->issue(Admin::class, $subject->id, 'admin')->toArray()['access_token'];
        DB::table('admin_roles')->where('id', $ids[0])->update(['status' => false]);
        DB::table('admin_roles')->where('id', $ids[1])->update(['deleted_at' => now()]);
        $this->app->instance(\PTAdmin\Schema\Contracts\SchemaScopeResolverInterface::class, new class($ids) implements \PTAdmin\Schema\Contracts\SchemaScopeResolverInterface {
            public function __construct(private array $ids) {}
            public function resolve(mixed $subject, string $resourceKey, string $action): ?\PTAdmin\Schema\Contract\ServerConstraint
            {
                self::assertView($resourceKey, $action);
                return new \PTAdmin\Schema\Contract\ServerConstraint(['field' => 'id', 'operator' => 'in', 'value' => array_slice($this->ids, 0, 2)]);
            }
            private static function assertView(string $resource, string $action): void
            {
                \PHPUnit\Framework\Assert::assertSame('admin.admin_roles', $resource);
                \PHPUnit\Framework\Assert::assertSame('view', $action);
            }
        });
        $this->withToken($token)->postJson('/ptadmin/authorization/roles', ['ids' => $ids])
            ->assertOk()->assertJsonCount(1, 'data.roles')->assertJsonPath('data.roles.0.id', $ids[0])
            ->assertJsonPath('data.roles.0.enabled', false)->assertJsonPath('data.incomplete', true);
        $this->postJson('/ptadmin/authorization/roles', ['ids' => []])->assertOk()->assertJsonPath('data.incomplete', false);
        $this->postJson('/ptadmin/authorization/roles', ['ids' => [-1]])->assertStatus(422);
        DB::table('admin_grants')->where('subject_type', 'admin')->where('subject_id', (string) $subject->id)->update(['effect' => 'deny']);
        $this->postJson('/ptadmin/authorization/roles', ['ids' => $ids])->assertForbidden();
    }

    private function seedRows(string $resource, int $size): array
    {
        $expected = [];
        for ($index = 1; $index <= $size; $index++) {
            $suffix = $size.'-'.$index;
            $admin = Admin::query()->forceCreate(['username' => 'query-'.$suffix, 'nickname' => '账号'.$suffix, 'password' => 'secret', 'status' => true]);
            $roleId = DB::table('admin_roles')->insertGetId(['code' => 'query-'.$suffix, 'name' => '角色'.$suffix, 'status' => true, 'created_at' => now(), 'updated_at' => now()]);
            $key = 'query.resource-'.$suffix;
            $permissionId = DB::table('admin_resources')->insertGetId(['resource_key' => $key, 'title' => $key, 'status' => true,
                'meta_json' => json_encode(['abilities' => ['read'], 'scopes' => ['all']]), 'created_at' => now(), 'updated_at' => now()]);
            DB::table('admin_user_roles')->insert(['admin_id' => $admin->id, 'role_id' => $roleId, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('admin_grants')->insert(['subject_type' => $resource === 'admin.admin_roles' ? 'role' : 'admin',
                'subject_id' => (string) ($resource === 'admin.admin_roles' ? $roleId : $admin->id), 'resource_id' => $permissionId,
                'effect' => 'allow', 'abilities_json' => '["read"]', 'scope_type' => 'all', 'created_at' => now(), 'updated_at' => now()]);
            $id = match ($resource) {
                'admin.admin_users' => $admin->id,
                'admin.admin_roles' => $roleId,
                'admin.login_logs' => DB::table('admin_login_logs')->insertGetId(['admin_id' => $admin->id, 'username' => $admin->username,
                    'successful' => true, 'user_agent' => '', 'created_at' => now()]),
                'admin.operation_records' => DB::table('admin_operation_records')->insertGetId(['admin_id' => $admin->id,
                    'action' => 'update', 'method' => 'PUT', 'path' => '/test', 'status_code' => 200, 'successful' => true, 'created_at' => now()]),
            };
            $expected[$id] = ['role_id' => $roleId, 'role_name' => '角色'.$suffix, 'permission' => $key, 'nickname' => $admin->nickname];
        }
        return $expected;
    }
}
