<?php
/**
 * public/api.php — 律诗助手 HTTP API（由 public/router.php 路由 /api/* 引入）。
 *
 *  POST /api/check    {poem, yun?}                 -> 单首检查结果
 *  POST /api/generate {topic, yun?, count?, form?}  -> 多候选 + 检查 + 排序
 *  GET  /api/yunbu                                  -> 106 韵 + 邻韵聚类
 *  GET  /api/demo                                   -> 七首易判错诗演示结果
 *
 * 全部数据与算法在本地；不访问任何外部服务。
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Bootstrap.php';

use Lishi\Pipeline;
use Lishi\Yunshu;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function api_json($data, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function api_body(): array
{
    $raw = file_get_contents('php://input') ?: '';
    if ($raw !== '') {
        $j = json_decode($raw, true);
        if (is_array($j)) {
            return $j;
        }
    }
    return $_POST;
}

try {
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($path === '/api/yunbu' && $method === 'GET') {
        api_json(['yunbu' => Yunshu::yunbu()]);
    }

    if ($path === '/api/demo' && $method === 'GET') {
        $demo = lishi_json(LISHI_DATA . '/demo_poems.json');
        $out = [];
        $fail = 0;
        foreach ($demo['poems'] as $p) {
            $r = Pipeline::check($p['text'], null);
            $yunMatch = ($r['yun']['id'] ?? null) === $p['expectYun'];
            if (!$yunMatch) {
                $fail++;
            }
            $out[] = ['meta' => $p, 'yunMatch' => $yunMatch, 'check' => $r];
        }
        api_json(['failures' => $fail, 'poems' => $out]);
    }

    if ($path === '/api/check' && $method === 'POST') {
        $b = api_body();
        $poem = (string)($b['poem'] ?? '');
        if (trim($poem) === '') {
            api_json(['ok' => false, 'error' => '缺少 poem 字段'], 400);
        }
        $yun = isset($b['yun']) && $b['yun'] !== '' ? (string)$b['yun'] : null;
        api_json(Pipeline::check($poem, $yun));
    }

    if ($path === '/api/generate' && $method === 'POST') {
        $b = api_body();
        $topic = trim((string)($b['topic'] ?? '秋江夜泊'));
        $yun = isset($b['yun']) && $b['yun'] !== '' ? (string)$b['yun'] : 'XP7';
        $count = max(1, min(8, (int)($b['count'] ?? 4)));
        $form = (string)($b['form'] ?? 'lü7');
        api_json(Pipeline::generate($topic, $yun, $count, $form));
    }

    api_json(['ok' => false, 'error' => '未知接口', 'path' => $path], 404);
} catch (Throwable $e) {
    api_json(['ok' => false, 'error' => $e->getMessage(), 'trace' => $e->getTraceAsString()], 500);
}
