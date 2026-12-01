<?php
/**
 * public/router.php — PHP 内置服务器路由：
 *   php -S 127.0.0.1:8000 public/router.php
 * 根路径返回单页应用；/api/* 交给 api.php；其余返回 false 由内置服务器处理静态文件。
 */

declare(strict_types=1);

$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

if ($uri === '/' || $uri === '/index.html') {
    header('Content-Type: text/html; charset=utf-8');
    readfile(__DIR__ . '/index.html');
    return true;
}

if (str_starts_with($uri, '/api/')) {
    require __DIR__ . '/api.php';
    return true;
}

return false;
