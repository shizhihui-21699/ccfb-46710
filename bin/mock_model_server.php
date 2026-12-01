#!/usr/bin/env php
<?php
/**
 * mock_model_server.php — 本地模拟模型 HTTP 服务（可选的服务边界演示）。
 *
 * 启动：
 *   php -S 127.0.0.1:8790 bin/mock_model_server.php
 * 调用：
 *   curl -s -X POST http://127.0.0.1:8790/generate \
 *        -H 'Content-Type: application/json' \
 *        -d '{"topic":"秋江夜泊","yun":"XP7","count":4,"form":"lü7"}'
 *
 * 主助手（bin/lvshi.php / public/api.php）默认在进程内使用同一个 MockModelService，
 * 也可把 ModelClient 指向本 HTTP 服务以模拟“模型服务”独立部署。
 */

declare(strict_types=1);

require dirname(__DIR__) . '/src/Bootstrap.php';

use Lishi\Model\MockModelService;

$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

header('Content-Type: application/json; charset=utf-8');

if ($uri === '/health' && $method === 'GET') {
    echo json_encode(['status' => 'ok', 'model' => 'local-mock-lvshi-v1'], JSON_UNESCAPED_UNICODE);
    return true;
}

if ($uri === '/generate' && $method === 'POST') {
    $body = json_decode(file_get_contents('php://input') ?: '', true) ?: $_POST;
    try {
        $resp = (new MockModelService())->generate($body ?: []);
        echo json_encode($resp, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    return true;
}

http_response_code(404);
echo json_encode(['error' => 'not found', 'routes' => ['GET /health', 'POST /generate']], JSON_UNESCAPED_UNICODE);
return true;
