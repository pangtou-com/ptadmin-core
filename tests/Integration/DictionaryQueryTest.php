<?php

declare(strict_types=1);

namespace PTAdmin\Core\Tests\Integration;

use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\TestCase;
use PTAdmin\Core\Dictionary\DictionaryResolver;
use PTAdmin\Core\Dictionary\DictionaryService;
use PTAdmin\Core\Dictionary\Models\DictionaryItem;

final class DictionaryQueryTest extends TestCase
{
    public function testSyncMatchesExistingEntriesAcrossTenAndHundredDictionariesInOneBatch(): void
    {
        (require dirname(__DIR__, 2).'/database/migrations/2026_09_20_000010_create_admin_dictionary_tables.php')->up();
        $sync = app(\PTAdmin\Core\Dictionary\DictionarySynchronizer::class);
        foreach ([10, 100] as $size) {
            $definitions = [];
            foreach (range(1, $size) as $id) {
                $definitions[] = ['code' => 'test.dict'.$id, 'title' => '字典'.$id,
                    'entries' => [['value' => 'shared', 'label' => '选项'.$id]]];
            }
            $sync->syncDefinitions($definitions, 'system', 'ptadmin');
            DB::enableQueryLog();
            DB::flushQueryLog();
            self::assertSame($size, $sync->syncDefinitions($definitions, 'system', 'ptadmin'));
            $queries = DB::getQueryLog();
            DB::disableQueryLog();
            self::assertCount(2, array_filter($queries, static fn ($query) => str_starts_with($query['query'], 'select')));
            self::assertSame($size, DictionaryItem::query()->where('enabled', true)->distinct()->count('label'));
        }
    }

    public function testFreshAndChangedDictionaryEntriesAreWrittenInBatches(): void
    {
        (require dirname(__DIR__, 2).'/database/migrations/2026_09_20_000010_create_admin_dictionary_tables.php')->up();
        $sync = app(\PTAdmin\Core\Dictionary\DictionarySynchronizer::class);
        foreach ([10, 100] as $size) {
            $definitions = [];
            foreach (range(1, $size) as $id) {
                $definitions[] = ['code' => 'test.d'.$size.'_'.$id, 'title' => '初始'.$id,
                    'entries' => [['value' => 'number'.$id, 'label' => '初始'.$id]]];
            }
            foreach (['create', 'change'] as $operation) {
                if ($operation === 'change') {
                    foreach ($definitions as &$definition) {
                        $definition['title'] .= ' changed';
                        $definition['entries'][0]['label'] .= ' changed';
                    }
                    unset($definition);
                }
                DB::enableQueryLog();
                DB::flushQueryLog();
                self::assertSame($size, $sync->syncDefinitions($definitions, 'system', 'owner'.$size));
                $count = count(DB::getQueryLog());
                DB::disableQueryLog();
                self::assertSame(($operation === 'create' ? 5 : 4) + 2 * (int) ceil($size / 50), $count);
                $labels = DictionaryItem::query()->where('owner_code', 'owner'.$size)->pluck('label', 'value');
                self::assertCount($size, $labels);
                foreach ($definitions as $definition) {
                    $entry = $definition['entries'][0];
                    self::assertSame($entry['label'], $labels[$entry['value']]);
                }
            }
        }
    }

    public function testDeleteSoftDeletesAllItemsWithConstantQueries(): void
    {
        (require dirname(__DIR__, 2).'/database/migrations/2026_09_20_000010_create_admin_dictionary_tables.php')->up();
        $service = new DictionaryService();
        foreach ([10, 100] as $size) {
            $code = 'test.remove'.$size;
            $dictionary = $service->create(['code' => $code, 'title' => '删除测试', 'value_type' => 'string']);
            foreach (range(1, $size) as $index) {
                $service->createItem($code, ['value' => 'v'.$index, 'label' => '条目'.$index]);
            }
            DB::enableQueryLog();
            DB::flushQueryLog();
            $service->delete($code);
            self::assertCount(3, DB::getQueryLog());
            DB::disableQueryLog();
            self::assertSame($size, DictionaryItem::onlyTrashed()->where('dict_id', $dictionary['id'])->count());
        }
    }

    public function testMultipleValuesUseBatchedReadsAndPreserveHistoricalSelections(): void
    {
        (require dirname(__DIR__, 2).'/database/migrations/2026_09_20_000010_create_admin_dictionary_tables.php')->up();
        $service = new DictionaryService();
        $resolver = new DictionaryResolver($service);
        $code = 'test.multiple';
        $service->create(['code' => $code, 'title' => '选项', 'value_type' => 'string']);
        $values = [];
        foreach ([10, 100] as $size) {
            for ($index = count($values) + 1; $index <= $size; $index++) {
                $value = 'v'.$index;
                $values[] = $value;
                $service->createItem($code, ['value' => $value, 'label' => '选项'.$index]);
            }
            DB::enableQueryLog();
            DB::flushQueryLog();
            $candidates = $resolver->candidates($code, ['limit' => 100, 'values' => $values], 'string');
            self::assertCount(4, DB::getQueryLog());
            self::assertCount($size, $candidates['results']);
            self::assertSame($values, array_column($candidates['selected'], 'value'));
            DB::flushQueryLog();
            $resolver->assertAllowed($code, $values, true, 'string');
            self::assertCount(2, DB::getQueryLog());
            DB::disableQueryLog();
        }
        DictionaryItem::query()->where('value', 'v1')->delete();
        DictionaryItem::query()->where('value', 'v2')->update(['enabled' => false]);
        $selected = $resolver->candidates($code, ['values' => ['v2', 'v3', 'v1', 'missing', 'v2']], 'string')['selected'];
        self::assertSame(['v2', 'v3', 'v1', 'v2'], array_column($selected, 'value'));
        self::assertSame([true, false, true, true], array_column($selected, 'disabled'));
        $this->expectException(\InvalidArgumentException::class);
        $resolver->assertAllowed($code, ['v3', 'v2'], true, 'string');
    }
}
