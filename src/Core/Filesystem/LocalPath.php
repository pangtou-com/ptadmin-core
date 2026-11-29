<?php

declare(strict_types=1);

namespace PTAdmin\Core\Filesystem;

/** 本地文件路径转换为清单使用的斜杠形式；不用于修正外部 ZIP 或 manifest 路径。 */
final class LocalPath
{
    public static function normalize(string $path): string
    {
        // Unix 文件名中的反斜杠不是分隔符，保留它供包路径校验拒绝，不能映射成另一文件。
        return str_replace(DIRECTORY_SEPARATOR, '/', $path);
    }

    /** 按目录边界截取相对路径；安全边界检查须由调用方先对两端执行 realpath。 */
    public static function relativeTo(string $path, string $directory): ?string
    {
        $path = self::normalize($path);
        $prefix = rtrim(self::normalize($directory), '/').'/';

        return str_starts_with($path, $prefix) && strlen($path) > strlen($prefix)
            ? substr($path, strlen($prefix)) : null;
    }
}
