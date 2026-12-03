<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(static function (): void {
            foreach (['admin_resources', 'admin_menus'] as $table) {
                $updates = [];
                $rows = DB::table($table)->whereNotNull('meta_json')->get();
                foreach ($rows as $row) {
                    try {
                        $decoded = json_decode($row->meta_json, false, 512, JSON_THROW_ON_ERROR);
                    } catch (JsonException $error) {
                        throw new JsonException($table.' #'.$row->id.' 元数据 JSON 无效：'.$error->getMessage(), previous: $error);
                    }
                    if ($decoded === null || $decoded === []) {
                        continue;
                    }
                    if (!$decoded instanceof stdClass) {
                        throw new JsonException($table.' #'.$row->id.' 元数据必须是 JSON 对象或 null。');
                    }
                    $meta = json_decode($row->meta_json, true, 512, JSON_THROW_ON_ERROR);
                    $changed = false;
                    $values = (array) $row;
                    if (array_key_exists('resource_key', $meta)) {
                        $meta['target_resource_key'] ??= $meta['resource_key'];
                        unset($meta['resource_key']);
                        $changed = true;
                    }
                    if ($table === 'admin_menus' && array_key_exists('icon', $meta)) {
                        $values['icon'] ??= $meta['icon'];
                        unset($meta['icon']);
                        $changed = true;
                    }
                    if ($changed) {
                        $values['meta_json'] = json_encode($meta, JSON_THROW_ON_ERROR);
                        $values['updated_at'] = now();
                        $updates[] = $values;
                    }
                }
                $columns = $table === 'admin_menus' ? ['meta_json', 'icon', 'updated_at'] : ['meta_json', 'updated_at'];
                foreach (array_chunk($updates, 100) as $batch) {
                    DB::table($table)->upsert($batch, ['id'], $columns);
                }
            }
        });
    }

    public function down(): void
    {
        // 现行字段保留原值，回滚不重新制造已移除的元数据别名。
    }
};
