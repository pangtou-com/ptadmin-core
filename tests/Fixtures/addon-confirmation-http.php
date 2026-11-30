<?php

declare(strict_types=1);

// 独立进程启动真实 HTTP Kernel，验证插件切换期间任务请求不依赖父进程已加载的类。
require $argv[1].'/vendor/autoload.php';
$input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$app = require $argv[1].'/bootstrap/app.php';
$request = \Illuminate\Http\Request::create($input['path'], $input['method'], server: [
    'HTTP_AUTHORIZATION' => 'Bearer '.$input['token'],
    'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
], content: json_encode($input['body'] ?? [], JSON_THROW_ON_ERROR));
$kernel = $app->make(\Illuminate\Contracts\Http\Kernel::class);
$response = $kernel->handle($request);
echo json_encode(['status' => $response->getStatusCode(), 'body' => json_decode($response->getContent(), true)], JSON_THROW_ON_ERROR);
$kernel->terminate($request, $response);
