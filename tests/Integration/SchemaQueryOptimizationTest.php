<?php

declare(strict_types=1);

namespace PTAdmin\Core\Tests\Integration;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema as DatabaseSchema;
use Orchestra\Testbench\TestCase;
use PTAdmin\Schema\Contracts\SchemaAuthorizationInterface;
use PTAdmin\Schema\Contracts\ResourceServiceInterface;
use PTAdmin\Schema\Contracts\SchemaSubjectContextInterface;
use PTAdmin\Schema\Runtime\RuntimeEngine;
use PTAdmin\Schema\Runtime\TreeService;
use PTAdmin\Core\Providers\PTAdminServiceProvider;

final class SchemaQueryOptimizationTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [PTAdminServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('auth.guards.ptadmin', ['driver' => 'ptadmin-session']);
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMetadataTables();
        DatabaseSchema::create('schema_tree_nodes', static function (Blueprint $table): void {
            $table->id();
            $table->bigInteger('parent_id')->nullable();
            $table->integer('sort');
            $table->string('title');
        });
        $this->createResourceTable('schema_categories', ['label']);
        $this->createResourceTable('schema_orders', ['category_id', 'category_name']);
        $this->seedResource('test.tree', 'schema_tree_nodes', [
            'name' => 'tree',
            'tree' => ['enabled' => true, 'key_field' => 'id', 'parent_field' => 'parent_id', 'order_field' => 'sort'],
            'fields' => [
                ['name' => 'parent_id', 'type' => 'integer', 'persisted' => true],
                ['name' => 'sort', 'type' => 'integer', 'persisted' => true],
                ['name' => 'title', 'type' => 'string', 'persisted' => true],
            ],
        ]);
        $this->seedResource('test.categories', 'schema_categories', [
            'name' => 'categories',
            'fields' => [
                ['name' => 'label', 'type' => 'string', 'persisted' => true],
            ],
        ]);
        $this->seedResource('test.orders', 'schema_orders', [
            'name' => 'orders',
            'fields' => [
                ['name' => 'category_id', 'type' => 'integer', 'persisted' => true, 'reference' => [
                    'resource' => 'test.categories', 'value_field' => 'id', 'label_field' => 'label',
                ]],
                ['name' => 'category_name', 'type' => 'string', 'persisted' => true, 'reference' => [
                    'resource' => 'test.categories', 'value_field' => 'id', 'label_field' => 'label',
                ], 'extensions' => ['mirror' => ['from_field' => 'category_id', 'source_field' => 'label']]],
            ],
        ]);
    }

    public function testTreeReadQueryCountIsIndependentOfNodeCount(): void
    {
        $this->insertTreeNodes(8);
        $small = $this->countQueries(fn (): array => (new TreeService())->getTree(['resource' => 'test.tree']));

        $this->insertTreeNodes(80);
        $large = $this->countQueries(fn (): array => (new TreeService())->getTree(['resource' => 'test.tree']));

        self::assertLessThanOrEqual(10, $small);
        self::assertLessThanOrEqual($small + 1, $large);
    }

    public function testReorderSiblingsWritesPositionsInOneBatchAndRollsBackInvalidMoves(): void
    {
        $tree = new TreeService();
        $counts = [];
        foreach ([10, 100] as $size) {
            DB::table('schema_tree_nodes')->delete();
            $this->insertTreeRoots($size);
            $counts[] = $this->countQueries(function () use ($tree, $size): void {
                $tree->moveNode(['resource' => 'test.tree', 'id' => $size, 'before_id' => 1]);
            });
            self::assertSame([$size, ...range(1, $size - 1)], DB::table('schema_tree_nodes')->orderBy('sort')->pluck('id')->all());
            try {
                $tree->moveNode(['resource' => 'test.tree', 'id' => $size, 'parent_id' => 2, 'before_id' => 1]);
                self::fail('不同父节点不能作为排序锚点');
            } catch (\PTAdmin\Schema\Contract\SchemaError $error) {
                self::assertStringContainsString('sibling', $error->getMessage());
            }
            self::assertNull(DB::table('schema_tree_nodes')->where('id', $size)->value('parent_id'));
        }
        self::assertSame($counts[0], $counts[1]);
    }

    public function testTreeQueryChunksLargeParentValueSets(): void
    {
        $this->insertTreeRoots(1100);
        $children = [];
        foreach (range(1, 1100) as $parentId) {
            $children[] = [
                'id' => 1100 + $parentId,
                'parent_id' => $parentId,
                'sort' => 1100 + $parentId,
                'title' => '子节点 '.$parentId,
            ];
        }
        foreach (array_chunk($children, 200) as $chunk) {
            DB::table('schema_tree_nodes')->insert($chunk);
        }

        $roots = (new TreeService())->listRoots(['resource' => 'test.tree']);
        $tree = (new TreeService())->getTree(['resource' => 'test.tree']);

        self::assertCount(1100, $roots['items']);
        self::assertSame(1, $roots['items'][0]['children_count']);
        self::assertCount(1100, $tree['items']);
        self::assertCount(1, $tree['items'][0]['children']);
    }

    public function testSubtreeReadsOnlyDescendantsOfRequestedRoot(): void
    {
        DB::table('schema_tree_nodes')->insert([
            ['id' => 1, 'parent_id' => null, 'sort' => 1, 'title' => '目标根'],
            ['id' => 2, 'parent_id' => 1, 'sort' => 2, 'title' => '目标子节点'],
            ['id' => 3, 'parent_id' => 2, 'sort' => 3, 'title' => '目标孙节点'],
        ]);
        $this->insertTreeNodes(1000);
        $queries = [];
        DB::listen(static function ($query) use (&$queries): void {
            $queries[] = strtolower($query->sql);
        });

        $result = (new TreeService())->getSubtree(['resource' => 'test.tree', 'root_id' => 1]);

        self::assertSame([2, 3], array_column($result['items'], 'id'));
        self::assertNotEmpty(array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'schema_tree_nodes') && str_contains($sql, 'parent_id') && str_contains($sql, ' in ')));
        self::assertSame([], array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'schema_tree_nodes') && str_starts_with($sql, 'select *') && !str_contains($sql, ' where ')));
    }

    public function testLimitedTreeReadsOnlyTheRequestedBranchAndPreservesBoundaryCounts(): void
    {
        DB::table('schema_tree_nodes')->insert([
            ['id' => 1, 'parent_id' => null, 'sort' => 1, 'title' => '根'],
            ['id' => 2, 'parent_id' => 1, 'sort' => 2, 'title' => '子'],
            ['id' => 3, 'parent_id' => 2, 'sort' => 3, 'title' => '孙'],
            ['id' => 4, 'parent_id' => 0, 'sort' => 4, 'title' => '其他根'],
        ]);
        DB::enableQueryLog();
        $trees = new TreeService();
        $params = ['resource' => 'test.tree', 'max_depth' => 1];
        $roots = $trees->getTree($params)['items'];
        self::assertSame([1, 4], array_column($roots, 'id'));
        $branch = $trees->getTree($params + ['root_id' => 1, 'include_root' => true])['items'];
        self::assertSame([1], array_column($branch, 'id'));
        self::assertSame(2, $branch[0]['children'][0]['id']);
        self::assertSame(1, $branch[0]['children'][0]['children_count']);
        $children = $trees->getTree($params + ['root_id' => 1])['items'];
        self::assertSame(3, $children[0]['children'][0]['id']);
        $recursive = array_filter(DB::getQueryLog(), static fn (array $query): bool => str_contains($query['query'], 'tree_depth < ?'));
        self::assertCount(3, $recursive);
    }

    public function testStringTreeRootsAcceptNullZeroAndEmptyString(): void
    {
        $this->createResourceTable('schema_keyed_nodes', ['code', 'parent_key', 'sort']);
        $this->seedResource('test.keyed', 'schema_keyed_nodes', [
            'name' => 'keyed',
            'tree' => ['enabled' => true, 'key_field' => 'code', 'parent_field' => 'parent_key', 'order_field' => 'sort'],
            'fields' => [
                ['name' => 'code', 'type' => 'string', 'persisted' => true],
                ['name' => 'parent_key', 'type' => 'string', 'persisted' => true],
                ['name' => 'sort', 'type' => 'integer', 'persisted' => true],
            ],
        ]);
        foreach ([null, '0', '', 'root3'] as $index => $parent) {
            DB::table('schema_keyed_nodes')->insert(['id' => $index + 1, 'code' => 'root'.($index + 1), 'parent_key' => $parent, 'sort' => $index]);
        }
        $trees = new TreeService();
        $query = ['resource' => 'test.keyed'];
        self::assertSame([1, 2, 3], array_column($trees->listRoots($query)['items'], 'id'));
        $roots = $trees->getTree($query + ['max_depth' => 1])['items'];
        self::assertSame([1, 2, 3], array_column($roots, 'id'));
        self::assertSame([4], array_column($roots[2]['children'], 'id'));
    }

    public function testAncestorLookupDoesNotLoadUnrelatedTreeRows(): void
    {
        DB::table('schema_tree_nodes')->insert([
            ['id' => 1, 'parent_id' => null, 'sort' => 1, 'title' => '根节点'],
            ['id' => 2, 'parent_id' => 1, 'sort' => 2, 'title' => '父节点'],
            ['id' => 3, 'parent_id' => 2, 'sort' => 3, 'title' => '当前节点'],
        ]);
        $this->insertTreeNodes(1000);
        $queries = [];
        DB::listen(static function ($query) use (&$queries): void {
            $queries[] = strtolower($query->sql);
        });

        $result = (new TreeService())->getAncestors([
            'resource' => 'test.tree',
            'id' => 3,
            'include_self' => true,
        ]);

        self::assertSame([1, 2, 3], array_column($result['items'], 'id'));
        self::assertSame([], array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'schema_tree_nodes') && str_starts_with($sql, 'select *') && !str_contains($sql, ' where ')));
    }

    public function testResourceListLoadsVersionsInOneBatch(): void
    {
        $result = null;
        $queries = $this->countQueries(function () use (&$result): void {
            $result = app(ResourceServiceInterface::class)->listResources(['page' => 1, 'limit' => 3]);
        });

        self::assertLessThanOrEqual(4, $queries);
        self::assertCount(3, $result->results);
    }

    public function testResourceListSeparatesEditableAndReadonlyDesignModels(): void
    {
        DB::table('schema_resources')->where('resource_key', 'test.tree')->update(['source_type' => 'studio', 'status' => 'active']);
        DB::table('schema_resources')->where('resource_key', 'test.categories')->update(['source_type' => 'custom', 'status' => 'archived']);
        DB::table('schema_resources')->where('resource_key', 'test.orders')->update(['source_type' => 'code', 'status' => 'active']);

        $editable = app(ResourceServiceInterface::class)->listResources(['design_scope' => 'editable']);
        $readonly = app(ResourceServiceInterface::class)->listResources(['design_scope' => 'readonly']);

        self::assertSame(['test.tree'], array_column($editable->toArray()['results'], 'resource_key'));
        self::assertSame(['test.orders', 'test.categories'], array_column($readonly->toArray()['results'], 'resource_key'));
    }

    public function testRelationSelectedValuesAreLoadedInOneBatch(): void
    {
        foreach (range(1, 60) as $id) {
            DB::table('schema_categories')->insert(['id' => $id, 'label' => '分类 '.$id]);
        }
        $runtime = $this->runtime();
        $values = range(1, 60);
        $result = null;
        $queries = $this->countQueries(function () use ($runtime, $values, &$result): void {
            $result = $runtime->relationCandidates([
                'resource' => 'test.orders',
                'field' => 'category_id',
                'values' => $values,
                'limit' => 1,
            ]);
        });

        self::assertLessThanOrEqual(10, $queries);
        self::assertCount(60, $result['selected']);
    }

    public function testDetailBatchesMultiReferenceLabelsAndPreservesOrderAndDatabaseEquality(): void
    {
        $this->createResourceTable('test_multi_refs', ['categories']);
        $this->seedResource('test.multi_refs', 'test_multi_refs', ['name' => 'multi_refs', 'fields' => [
            ['name' => 'categories', 'type' => 'integer', 'multiple' => true, 'persisted' => true,
                'reference' => ['resource' => 'test.categories', 'value_field' => 'id', 'label_field' => 'label']],
        ]]);
        foreach (range(1, 100) as $id) {
            DB::table('schema_categories')->insert(['id' => $id, 'label' => '分类'.$id]);
        }
        $runtime = $this->runtime();
        $counts = [];
        foreach ([10, 100] as $size) {
            $values = [...range($size, 1), '01', 99999];
            $row = DB::table('test_multi_refs')->insertGetId(['categories' => json_encode($values)]);
            $counts[] = $this->countQueries(function () use ($runtime, $row, $size): void {
                $detail = $runtime->detail(['resource' => 'test.multi_refs', 'id' => $row]);
                self::assertSame([...array_map(static fn ($id) => '分类'.$id, range($size, 1)), '分类1'], $detail['item']['_categories_label']);
            });
        }
        self::assertSame($counts[0], $counts[1]);
    }

    public function testWritingClosedDictionaryFieldsUsesTwoDictionaryReads(): void
    {
        (require dirname(__DIR__, 2).'/database/migrations/2026_09_20_000010_create_admin_dictionary_tables.php')->up();
        DatabaseSchema::create('schema_publish_tasks', static function (Blueprint $table): void {
            $table->id();
            $table->integer('resource_id');
            $table->string('status');
        });
        $sync = app(\PTAdmin\Core\Dictionary\DictionarySynchronizer::class);
        $runtime = $this->runtime();
        $counts = [];
        foreach ([10, 100] as $size) {
            $fields = [];
            $data = [];
            $definitions = [];
            foreach (range(1, $size) as $id) {
                $field = 'field_'.$id;
                $code = 'test.dict'.$id;
                $value = 'v'.$id;
                $fields[] = ['name' => $field, 'type' => 'string', 'options' => ['mode' => 'dictionary',
                    'value_policy' => 'closed', 'dictionary' => ['code' => $code]]];
                $data[$field] = $value;
                $definitions[] = ['code' => $code, 'title' => $field, 'entries' => [['value' => $value, 'label' => $value]]];
            }
            $sync->syncDefinitions($definitions, 'system', 'ptadmin');
            $resource = 'test.dicts'.$size;
            $table = 'test_dicts'.$size;
            $this->createResourceTable($table, array_keys($data));
            $this->seedResource($resource, $table, ['name' => 'dicts'.$size, 'fields' => $fields]);
            DB::enableQueryLog();
            DB::flushQueryLog();
            $result = $runtime->create(['resource' => $resource, 'data' => $data]);
            $queries = array_column(DB::getQueryLog(), 'query');
            DB::disableQueryLog();
            $counts[] = count($queries);
            self::assertCount(2, array_filter($queries, static fn ($q) => str_contains($q, 'admin_dict')));
            self::assertSame($data, array_intersect_key($result['item'], $data));
            $data[$field] = '不存在';
            try {
                $runtime->create(['resource' => $resource, 'data' => $data]);
                self::fail('必须拒绝最后一个字段的非法选项');
            } catch (\PTAdmin\Schema\Contract\SchemaError $error) {
                self::assertSame($field, $error->details['field']);
            }
            self::assertSame(1, DB::table($table)->count());
        }
        self::assertSame($counts[0], $counts[1]);
    }

    public function testGeneratedValuesSelectFirstFreeSlugAndSequenceAcrossOccupiedRows(): void
    {
        DatabaseSchema::create('schema_publish_tasks', static function (Blueprint $table): void {
            $table->id();
            $table->integer('resource_id');
            $table->string('status');
        });
        $this->createResourceTable('test_generated', ['title', 'slug', 'serial']);
        $this->seedResource('test.generated', 'test_generated', ['name' => 'generated', 'fields' => [
            ['name' => 'title', 'type' => 'string', 'persisted' => true],
            ['name' => 'slug', 'type' => 'string', 'persisted' => true, 'extensions' => ['generator' => ['type' => 'slug', 'source_field' => 'title']]],
            ['name' => 'serial', 'type' => 'string', 'persisted' => true, 'extensions' => ['generator' => ['type' => 'sequence', 'pattern' => 'REF-{seq:3}']]],
        ]]);
        $runtime = $this->runtime();
        $counts = [];
        foreach ([10, 100] as $size) {
            DB::table('test_generated')->delete();
            $rows = [];
            foreach (range(1, $size) as $i) {
                $rows[] = ['title' => 'sample', 'slug' => $i === 1 ? 'sample' : 'sample-'.$i, 'serial' => sprintf('REF-%03d', $i)];
            }
            DB::table('test_generated')->insert($rows);
            $counts[] = $this->countQueries(function () use ($runtime, $size): void {
                $result = $runtime->create(['resource' => 'test.generated', 'data' => ['title' => 'sample']]);
                self::assertSame('sample-'.($size + 1), $result['item']['slug']);
                self::assertSame(sprintf('REF-%03d', $size + 1), $result['item']['serial']);
            });
        }
        self::assertSame($counts[0], $counts[1]);
    }

    public function testCreateClonesDistinctReferenceRowsInOneBatch(): void
    {
        DatabaseSchema::create('schema_publish_tasks', static function (Blueprint $table): void {
            $table->id();
            $table->integer('resource_id');
            $table->string('status');
        });
        foreach (range(1, 100) as $id) {
            DB::table('schema_categories')->insert(['id' => $id, 'label' => '分类'.$id]);
        }
        $counts = [];
        foreach ([10, 100] as $size) {
            $fields = [];
            $data = [];
            foreach (range(1, $size) as $id) {
                $data['source_'.$id] = $id;
                $fields[] = ['name' => 'source_'.$id, 'type' => 'integer', 'persisted' => true];
                $fields[] = ['name' => 'copy_'.$id, 'type' => 'string', 'persisted' => true,
                    'reference' => ['resource' => 'test.categories', 'value_field' => 'id', 'label_field' => 'label'],
                    'extensions' => ['clone' => ['from_field' => 'source_'.$id, 'source_field' => 'label']]];
            }
            $table = 'test_clones'.$size;
            $this->createResourceTable($table, array_column($fields, 'name'));
            $resource = 'test.clones'.$size;
            $this->seedResource($resource, $table, ['name' => 'clones'.$size, 'fields' => $fields]);
            $counts[] = $this->countQueries(function () use ($resource, $data, $size): void {
                $result = $this->runtime()->create(['resource' => $resource, 'data' => $data]);
                foreach (range(1, $size) as $id) {
                    self::assertSame('分类'.$id, $result['item']['copy_'.$id]);
                }
            });
        }
        self::assertSame($counts[0], $counts[1]);
    }

    public function testMirrorOutputIsLoadedInBatchForListRows(): void
    {
        DB::table('schema_categories')->insert([
            ['id' => 1, 'label' => '分类一'],
            ['id' => 2, 'label' => '分类二'],
        ]);
        $runtime = $this->runtime();
        DB::table('schema_orders')->insert(['id' => 1, 'category_id' => 2, 'category_name' => '']);
        $smallQueries = $this->countQueries(function () use ($runtime): void {
            $runtime->list(['resource' => 'test.orders', 'page' => 1, 'limit' => 60]);
        });
        foreach (range(2, 60) as $id) {
            DB::table('schema_orders')->insert(['id' => $id, 'category_id' => $id % 2 + 1, 'category_name' => '']);
        }

        $result = null;
        $largeQueries = $this->countQueries(function () use ($runtime, &$result): void {
            $result = $runtime->list(['resource' => 'test.orders', 'page' => 1, 'limit' => 60]);
        });

        self::assertLessThanOrEqual($smallQueries + 1, $largeQueries);
        self::assertSame('分类二', $result['results'][0]['category_name']);
        self::assertSame('分类一', $result['results'][1]['category_name']);
    }

    public function testRuntimeAndTreesUseTheCurrentSubjectAfterScopeChanges(): void
    {
        $authorization = new class implements SchemaAuthorizationInterface {
            public array $subjects = [];
            public function allows(mixed $subject, string $resourceKey, string $action): bool
            {
                $this->subjects[] = $subject;
                return true;
            }
        };
        $scopes = new class implements \PTAdmin\Schema\Contracts\SchemaScopeResolverInterface {
            public array $subjects = [];
            public function resolve(mixed $subject, string $resourceKey, string $action): ?\PTAdmin\Schema\Contract\ServerConstraint
            {
                $this->subjects[] = $subject;
                return null;
            }
        };
        $this->app->instance(SchemaAuthorizationInterface::class, $authorization);
        $this->app->instance(\PTAdmin\Schema\Contracts\SchemaScopeResolverInterface::class, $scopes);
        foreach (['first-admin', 'second-admin'] as $subject) {
            $this->app->forgetScopedInstances();
            app(SchemaSubjectContextInterface::class)->set($subject);
            app(RuntimeEngine::class)->list(['resource' => 'test.tree']);
            app(TreeService::class)->getTree(['resource' => 'test.tree']);
        }
        self::assertSame(['first-admin', 'second-admin'], $authorization->subjects);
        self::assertSame(['first-admin', 'first-admin', 'first-admin', 'second-admin', 'second-admin', 'second-admin'], $scopes->subjects);
    }

    public function testSameRuntimeEngineReadsReplacedAndClearedCache(): void
    {
        $path = sys_get_temp_dir().'/ptadmin-runtime-refresh-'.bin2hex(random_bytes(6)).'.php';
        $cache = new \PTAdmin\Schema\Runtime\RuntimeCacheStore($path);
        $fallback = new \PTAdmin\Schema\Runtime\RuntimeRegistry();
        $runtime = new RuntimeEngine(
            new class implements SchemaAuthorizationInterface {
                public function allows(mixed $subject, string $resourceKey, string $action): bool { return true; }
            },
            subjectContext: app(SchemaSubjectContextInterface::class),
            runtimeRegistry: $fallback,
            runtimeCache: $cache,
            runtimeExecutor: app(\PTAdmin\Schema\Runtime\RuntimeBindingExecutor::class),
        );
        try {
            foreach (['first', 'second'] as $method) {
                $registry = new \PTAdmin\Schema\Runtime\RuntimeRegistry();
                $registry->forOwner('app', 'host')->resource('test.tree')->hook('list.transform', CacheRefreshHandler::class, $method);
                // 模拟另一个进程更新同一路径的缓存。
                (new \PTAdmin\Schema\Runtime\RuntimeCacheStore($path))->write($registry->build());
                self::assertSame([['revision' => $method]], $runtime->list(['resource' => 'test.tree'])['results']);
            }
            $cache->clear();
            self::assertSame([], $runtime->list(['resource' => 'test.tree'])['results']);
        } finally {
            $cache->clear();
        }
    }

    public function testBatchOutputEnrichesListsDetailsAndEveryTreeResponseOnce(): void
    {
        $this->insertTreeNodes(3);
        $registry = new \PTAdmin\Schema\Runtime\RuntimeRegistry();
        $registry->forOwner('app', 'host')->resource('test.tree')
            ->hook('output.transform', BatchOutputHandler::class, 'row')
            ->hook('output.batch.transform', BatchOutputHandler::class, 'batch')
            ->hook('list.transform', BatchOutputHandler::class, 'page');
        $cache = new \PTAdmin\Schema\Runtime\RuntimeCacheStore(sys_get_temp_dir().'/batch-output-'.bin2hex(random_bytes(6)).'.php');
        $executor = app(\PTAdmin\Schema\Runtime\RuntimeBindingExecutor::class);
        $runtime = new RuntimeEngine(
            new class implements SchemaAuthorizationInterface {
                public function allows(mixed $subject, string $resourceKey, string $action): bool
                {
                    return true;
                }
            },
            subjectContext: app(SchemaSubjectContextInterface::class),
            runtimeRegistry: $registry, runtimeCache: $cache, runtimeExecutor: $executor,
        );
        $trees = new TreeService(runtimeRegistry: $registry, runtimeCache: $cache, runtimeExecutor: $executor);
        BatchOutputHandler::$batches = [];
        $page = $runtime->list(['resource' => 'test.tree', 'page' => 2, 'limit' => 2, 'sorts' => [['field' => 'id', 'order' => 'asc']]]);
        self::assertSame(3, $page['total']);
        self::assertSame([[3]], BatchOutputHandler::$batches);
        self::assertSame('row,batch,page', $page['results'][0]['stages']);
        $detail = $runtime->detail(['resource' => 'test.tree', 'id' => 2]);
        self::assertSame('row,batch', $detail['item']['stages']);
        self::assertSame([[3], [2]], BatchOutputHandler::$batches);
        foreach ([
            ['listRoots', [], [1]],
            ['listChildren', ['parent_id' => 1], [2, 3]],
            ['getTree', [], [1, 2, 3]],
            ['getSubtree', ['root_id' => 1, 'include_root' => true], [1, 2, 3]],
            ['getAncestors', ['id' => 2, 'include_self' => true], [1, 2]],
            ['moveNode', ['id' => 3, 'parent_id' => 2], [3]],
        ] as [$method, $input, $ids]) {
            BatchOutputHandler::$batches = [];
            $response = $trees->{$method}(['resource' => 'test.tree'] + $input);
            self::assertSame([$ids], BatchOutputHandler::$batches, $method);
            $nodes = isset($response['node']) ? [$response['node']] : $response['items'];
            $check = function (array $nodes) use (&$check): void {
                foreach ($nodes as $node) {
                    self::assertSame('row,batch', $node['item']['stages']);
                    $check($node['children'] ?? []);
                }
            };
            $check($nodes);
            if ($method === 'getTree') {
                self::assertCount(1, $nodes);
                self::assertSame([2, 3], array_column(array_column($nodes[0]['children'], 'item'), 'id'));
            }
        }
        BatchOutputHandler::$batches = [];
        $empty = $runtime->list(['resource' => 'test.tree', 'page' => 10, 'limit' => 2]);
        self::assertSame([], $empty['results']);
        self::assertSame([], BatchOutputHandler::$batches);
    }

    private function runtime(): RuntimeEngine
    {
        $authorization = new class implements SchemaAuthorizationInterface {
            public function allows(mixed $subject, string $resourceKey, string $action): bool
            {
                return true;
            }
        };
        $subjectContext = new class implements SchemaSubjectContextInterface {
            public function set(mixed $subject): void
            {
            }

            public function get(): mixed
            {
                return null;
            }
        };

        return new RuntimeEngine($authorization, null, $subjectContext, dictionaryResolver: app(\PTAdmin\Core\Dictionary\DictionaryResolver::class));
    }

    private function countQueries(callable $callback): int
    {
        $count = 0;
        DB::listen(static function () use (&$count): void {
            ++$count;
        });
        $callback();

        return $count;
    }

    private function createMetadataTables(): void
    {
        DatabaseSchema::create('schema_resources', static function (Blueprint $table): void {
            $table->id();
            $table->string('namespace')->default('');
            $table->string('name')->default('');
            $table->string('resource_key')->unique();
            $table->string('table_name');
            $table->string('migration_owner')->default('schema');
            $table->string('title')->default('');
            $table->text('description')->nullable();
            $table->string('source_type')->default('');
            $table->string('owner_type')->default('');
            $table->string('owner_code')->default('');
            $table->string('design_flow_id')->default('');
            $table->string('status');
            $table->unsignedBigInteger('active_version_id')->default(0);
            $table->boolean('allow_import')->default(false);
            $table->boolean('allow_export')->default(false);
            $table->boolean('allow_duplicate')->default(false);
            $table->boolean('allow_print')->default(false);
            $table->boolean('allow_recycle')->default(false);
            $table->boolean('allow_draft')->default(false);
            $table->string('draft_field')->default('');
            $table->json('draft_value')->nullable();
            $table->string('track_mode')->default('');
            $table->string('created_by')->default('');
            $table->string('updated_by')->default('');
            $table->timestamps();
        });
        DatabaseSchema::create('schema_resource_versions', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('resource_id');
            $table->unsignedInteger('version');
            $table->string('status');
            $table->json('schema_json');
            $table->string('checksum');
            $table->string('check_status')->default('none');
            $table->timestamps();
            $table->index(['resource_id', 'status']);
        });
    }

    /** @param list<string> $columns */
    private function createResourceTable(string $tableName, array $columns): void
    {
        DatabaseSchema::create($tableName, static function (Blueprint $table) use ($columns): void {
            $table->id();
            foreach ($columns as $column) {
                $table->string($column)->nullable();
            }
        });
    }

    /** @param array<string, mixed> $schema */
    private function seedResource(string $resourceKey, string $tableName, array $schema): void
    {
        $resourceId = DB::table('schema_resources')->insertGetId([
            'namespace' => 'test',
            'name' => str_replace('.', '_', substr($resourceKey, 5)),
            'resource_key' => $resourceKey,
            'table_name' => $tableName,
            'title' => $resourceKey,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $versionId = DB::table('schema_resource_versions')->insertGetId([
            'resource_id' => $resourceId,
            'version' => 1,
            'status' => 'active',
            'schema_json' => json_encode($schema, JSON_THROW_ON_ERROR),
            'checksum' => hash('sha256', $resourceKey),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('schema_resources')->where('id', $resourceId)->update(['active_version_id' => $versionId]);
    }

    private function insertTreeNodes(int $count): void
    {
        $start = (int) DB::table('schema_tree_nodes')->max('id') + 1;
        foreach (range($start, $start + $count - 1) as $id) {
            DB::table('schema_tree_nodes')->insert([
                'id' => $id,
                'parent_id' => $id === $start ? null : $start,
                'sort' => $id,
                'title' => '节点 '.$id,
            ]);
        }
    }

    private function insertTreeRoots(int $count): void
    {
        $rows = [];
        foreach (range(1, $count) as $id) {
            $rows[] = [
                'id' => $id,
                'parent_id' => null,
                'sort' => $id,
                'title' => '根节点 '.$id,
            ];
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('schema_tree_nodes')->insert($chunk);
        }
    }
}

final class CacheRefreshHandler
{
    public function first(\PTAdmin\Schema\Runtime\RuntimeHookContext $context, array $rows): array { return [['revision' => 'first']]; }
    public function second(\PTAdmin\Schema\Runtime\RuntimeHookContext $context, array $rows): array { return [['revision' => 'second']]; }
}


final class BatchOutputHandler
{
    public static array $batches = [];

    public function row(\PTAdmin\Schema\Runtime\RuntimeHookContext $context, array $row): array
    {
        $row['stages'] = 'row';
        return $row;
    }

    public function batch(\PTAdmin\Schema\Runtime\RuntimeHookContext $context, array $rows): array
    {
        self::$batches[] = array_column($rows, 'id');
        return array_map(static function (array $row): array {
            $row['stages'] .= ',batch';
            return $row;
        }, $rows);
    }

    public function page(\PTAdmin\Schema\Runtime\RuntimeHookContext $context, array $rows): array
    {
        return array_map(static function (array $row): array {
            $row['stages'] .= ',page';
            return $row;
        }, $rows);
    }
}
