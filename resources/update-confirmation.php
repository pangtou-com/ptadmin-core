<?php

declare(strict_types=1);

// 由本次更新生成的 maintenance.php 加载；路径固定在私有操作目录，不读取外部文件路径。
require_once __DIR__.'/SchemaConfirmationStore.php';
require_once __DIR__.'/UpdateConfirmationEndpoint.php';
$plan = json_decode((string) file_get_contents(__DIR__.'/plan.json'), true, 512, JSON_THROW_ON_ERROR);
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$taskPath = '/'.trim($plan['api_prefix'] ?? 'ptadmin', '/').'/tasks/'.basename($plan['task_directory']);
$endpoint = new \PTAdmin\Core\Updates\UpdateConfirmationEndpoint(new \PTAdmin\Core\Tasks\SchemaConfirmationStore($plan['task_directory']), $taskPath);
$body = file_get_contents('php://input', length: 4097);
$input = is_string($body) && strlen($body) <= 4096 ? json_decode($body, true) : null;
$response = $endpoint->handle($_SERVER['REQUEST_METHOD'] ?? 'GET', $path ?: '/', $_SERVER['HTTP_AUTHORIZATION'] ?? '', is_array($input) ? $input : []);
if ($response !== null) {
    http_response_code($response['status']);
    header('Cache-Control: no-store, private');
    header('X-Request-ID: '.bin2hex(random_bytes(16)));
    header('X-PTAdmin-Update: confirmation');
    if ($response['stream'] ?? false) {
        header('Content-Type: text/event-stream');
        header('X-Accel-Buffering: no');
        echo "event: snapshot\ndata: ".json_encode($response['body']['data'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n\nevent: reconnect\ndata: {}\n\n";
    } else {
        header('Content-Type: application/json');
        echo json_encode($response['body'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
    exit;
}
http_response_code(503);
header('Retry-After: 5');
header('X-PTAdmin-Update: maintenance');
echo '系统正在更新，请稍后刷新。';
exit;
