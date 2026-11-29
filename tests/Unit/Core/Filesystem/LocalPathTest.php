<?php

declare(strict_types=1);

namespace PTAdmin\Core\Tests\Unit\Core\Filesystem;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use PTAdmin\Core\Filesystem\LocalPath;

final class LocalPathTest extends TestCase
{
    public function testNativePathsKeepDirectoryBoundaries(): void
    {
        $root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ptadmin';
        self::assertSame('admin/users.schema.json', LocalPath::relativeTo($root.DIRECTORY_SEPARATOR.'admin'.DIRECTORY_SEPARATOR.'users.schema.json', $root));
        self::assertSame('file.json', LocalPath::relativeTo($root.'/file.json', $root.DIRECTORY_SEPARATOR));
        self::assertNull(LocalPath::relativeTo($root.'-other/file.json', $root));
        self::assertNull(LocalPath::relativeTo($root, $root));
        if (DIRECTORY_SEPARATOR === '/') {
            self::assertSame('data\\name.json', LocalPath::relativeTo($root.'/data\\name.json', $root));
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testWindowsSeparatorSemanticsForDriveAndUncPaths(): void
    {
        // 仅模拟路径字符串语义，不代替 Windows 文件系统或 FastCGI 实测。
        define('PTAdmin\\Core\\Filesystem\\DIRECTORY_SEPARATOR', '\\');
        foreach ([
            ['C:\\site\\themes\\default\\page.blade.php', 'C:\\site/themes/default/', 'page.blade.php'],
            ['C:/site/storage\\database/ptadmin.db', 'C:\\site', 'storage/database/ptadmin.db'],
            ['C:\\site\\vendor\\ptadmin\\core\\file.php', 'C:/site/', 'vendor/ptadmin/core/file.php'],
            ['C:\\file.json', 'C:\\', 'file.json'],
            ['\\\\server\\share\\site\\admin\\users.schema.json', '//server/share/site/', 'admin/users.schema.json'],
            ['C:\\site-other\\file.json', 'C:\\site', null],
            ['D:\\site\\file.json', 'C:\\site', null],
            ['\\\\server\\share-other\\file.json', '\\\\server\\share', null],
        ] as [$path, $directory, $expected]) {
            self::assertSame($expected, LocalPath::relativeTo($path, $directory), $path);
        }
    }
}
