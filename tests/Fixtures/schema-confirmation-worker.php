<?php

declare(strict_types=1);

require __DIR__.'/../../vendor/autoload.php';

$store = new \PTAdmin\Core\Tasks\SchemaConfirmationStore($argv[1]);
$deadline = microtime(true) + 10;
do {
    $state = $store->state();
    if (($state['schema_confirmation']['status'] ?? '') === 'pending') {
        file_put_contents($argv[1].'/observed.json', json_encode($state, JSON_THROW_ON_ERROR));
        if (($argv[2] ?? '') === 'change-source') {
            file_put_contents($argv[3], "\n", FILE_APPEND);
        }
        $store->approve($state['schema_confirmation']['id'], 7);
        exit(0);
    }
    usleep(20000);
} while (microtime(true) < $deadline);
fwrite(STDERR, '未观察到等待确认状态。');
exit(1);
