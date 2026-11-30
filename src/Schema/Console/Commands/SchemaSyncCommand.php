<?php

declare(strict_types=1);

namespace PTAdmin\Schema\Console\Commands;

use Illuminate\Console\Command;
use PTAdmin\Schema\Console\SchemaSyncOutput;
use PTAdmin\Schema\SchemaFile\SchemaFileSynchronizer;
use PTAdmin\Schema\SchemaFile\SchemaPublishGuidance;
use PTAdmin\Schema\SchemaFile\SchemaSourceDiscovery;
use Throwable;

final class SchemaSyncCommand extends Command
{
    protected $signature = 'schema:sync {--draft : 只同步草稿，不检查或发布资源}';

    protected $description = '扫描 database/schemas 下的代码型 Schema，并按安全策略同步发布';

    public function handle(SchemaSourceDiscovery $discovery, SchemaFileSynchronizer $synchronizer): int
    {
        try {
            $files = $discovery->discover();
            if ($files === []) {
                $this->components->info('没有发现 Schema 文件。');

                return self::SUCCESS;
            }
            $results = $synchronizer->sync($files, (bool) $this->option('draft'));
            $blocked = array_values(array_filter($results, static fn (array $result): bool => $result['status'] === 'blocked'));
            if ($blocked !== []) {
                throw SchemaPublishGuidance::blocked($blocked);
            }
            $this->table(
                ['资源', '状态', '风险', '文件'],
                array_map(static fn (array $result): array => [
                    $result['resource'],
                    $result['status'],
                    $result['risk'],
                    $result['path'],
                ], $results)
            );
            return self::SUCCESS;
        } catch (Throwable $exception) {
            SchemaSyncOutput::failure($this->output, $exception, 'Schema 同步失败', 'schema:sync');

            return self::FAILURE;
        }
    }
}
