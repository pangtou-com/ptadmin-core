<?php

declare(strict_types=1);

namespace PTAdmin\Schema\SchemaFile;

use PTAdmin\Schema\Contract\SchemaError;

/** 为代码型 Schema 的受阻发布生成一致的人工处理指引。 */
final class SchemaPublishGuidance
{
    /** @param list<array{resource:string,path:string,risk:string}> $blocked */
    public static function blocked(array $blocked, string $owner = ''): SchemaError
    {
        $lines = ['以下 Schema 变更已保留为草稿，需要检查后显式发布：'];
        foreach ($blocked as $result) {
            $lines[] = sprintf('资源：%s；风险：%s；文件：%s', $result['resource'], $result['risk'], $result['path']);
            if ($result['risk'] === 'destructive') {
                $lines[] = '请先备份数据库并检查变更；确认允许该资源的破坏性变更后执行：';
            } else {
                $lines[] = '请先检查变更并完成必要的数据补齐，再执行：';
            }
            $lines[] = 'php artisan schema:publish '.$result['resource'].($result['risk'] === 'destructive' ? ' --force' : '');
        }

        return new SchemaError('schema_publish_blocked', implode("\n", $lines), [
            'owner' => $owner,
            'blocked_schemas' => $blocked,
        ], stage: 'checking');
    }
}
