<?php

declare(strict_types=1);

namespace PTAdmin\Schema\Console;

use Illuminate\Console\OutputStyle;
use PTAdmin\Addon\Exception\AddonException;
use PTAdmin\Schema\Contract\SchemaError;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

/** 将同步诊断分成摘要、资源信息和处理步骤，命令保持独占一行便于复制。 */
final class SchemaSyncOutput
{
    /** 仅传播 Schema 结构化问题，不把 SQL、连接凭据或任意命令原始输出写入公开任务。 */
    public static function diagnostic(Throwable $exception): array
    {
        $resource = $exception instanceof SchemaError ? ($exception->details['resource_key'] ?? '') : '';
        $issues = $exception instanceof SchemaError ? array_slice($exception->issues, 0, 20) : [];
        $messages = array_map(static fn (array $issue): string => ($issue['path'] ?? '').'：'.($issue['message'] ?? ''), $issues);
        $message = $messages === [] ? '' : 'Schema '.$resource.' 校验失败：'.implode('；', $messages);
        return ['command' => 'ptadmin:sync', 'message' => mb_strcut(
            \PTAdmin\Core\Tasks\TaskRedactor::message(mb_scrub($message, 'UTF-8')), 0, 4000, 'UTF-8'),
        ];
    }

    public static function failure(OutputStyle $output, Throwable $exception, string $title, ?string $retry = null): void
    {
        $output->error($title);
        $blocked = $exception instanceof SchemaError && $exception->getSchemaCode() === 'schema_publish_blocked'
            || $exception instanceof AddonException && $exception->errorCode === 'schema_publish_blocked';
        if ($blocked) {
            self::blocked($output, $exception->details['blocked_schemas'], $exception->details['owner']);
        } elseif ($exception instanceof SchemaError && $exception->issues !== []) {
            $output->section('校验问题');
            $output->writeln('  资源：'.OutputFormatter::escape($exception->details['resource_key'] ?? ''));
            $output->newLine();
            $output->table(['字段 / 路径', '原因'], array_map(static fn (array $issue): array => [
                OutputFormatter::escape($issue['path']),
                OutputFormatter::escape($issue['message']),
            ], $exception->issues));
            $output->note('请先修正以上问题，--force 不能跳过校验。');
        } else {
            $output->section('失败原因');
            $output->writeln(OutputFormatter::escape($exception->getMessage()));
        }
        if ($retry !== null) {
            $output->section('处理完成后重新同步');
            self::command($output, 'php artisan '.$retry);
        }
    }

    /** @param list<array{resource:string,path:string,risk:string}> $blocked */
    private static function blocked(OutputStyle $output, array $blocked, string $owner): void
    {
        $output->section('待处理资源'.($owner === '' ? '' : ' · '.OutputFormatter::escape($owner)));
        $output->writeln('  '.count($blocked).' 个资源需要确认，已保留为草稿。');
        $output->newLine();
        $output->table(['资源', '风险'], array_map(static fn (array $result): array => [
            OutputFormatter::escape($result['resource']),
            $result['risk'] === 'destructive' ? '破坏性变更 (destructive)' : '需确认 (guarded)',
        ], $blocked));
        $output->section('处理步骤');
        foreach ($blocked as $index => $result) {
            $output->writeln(sprintf('  <options=bold>%d. %s</>', $index + 1, OutputFormatter::escape($result['resource'])));
            $output->writeln('     文件：'.OutputFormatter::escape($result['path']));
            $output->writeln($result['risk'] === 'destructive'
                ? '     先备份数据库并检查变更，确认后执行：'
                : '     检查变更并完成必要的数据补齐后执行：');
            $output->newLine();
            self::command($output, 'php artisan schema:publish '.$result['resource'].($result['risk'] === 'destructive' ? ' --force' : ''));
        }
    }

    private static function command(OutputStyle $output, string $command): void
    {
        $output->writeln('     <fg=cyan>'.OutputFormatter::escape($command).'</>');
        $output->newLine();
    }
}
