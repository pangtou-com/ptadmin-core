<?php

declare(strict_types=1);

// 私有更新目录中的 CLI 入口；不加载 Laravel，也不获取更新进程持有的执行锁。
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__.'/SchemaConfirmationStore.php';

try {
    $plan = json_decode((string) file_get_contents(__DIR__.'/plan.json'), true, 512, JSON_THROW_ON_ERROR);
    $store = new \PTAdmin\Core\Tasks\SchemaConfirmationStore($plan['task_directory']);
    $state = $store->state();
    $confirmation = $state['schema_confirmation'] ?? null;
    if ($state['status'] !== 'running' || !is_array($confirmation)) {
        throw new RuntimeException('当前任务没有等待确认的 Schema 变更，请核对任务状态。');
    }
    if (count($argv) === 1) {
        echo json_encode($confirmation, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
        echo '检查上述变更并备份后执行：php '.escapeshellarg(__FILE__).' --confirm='.$confirmation['id']."\n";
    } elseif (count($argv) === 2 && preg_match('/^--confirm=([a-f0-9]{64})$/D', $argv[1], $matches) === 1) {
        $store->approve($matches[1], 0);
        echo "已由服务器维护人员确认，原更新进程将继续执行。\n";
    } else {
        throw new RuntimeException('仅接受当前确认编号：--confirm=<id>；不带参数只查看变更。');
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage()."\n");
    exit(1);
}
