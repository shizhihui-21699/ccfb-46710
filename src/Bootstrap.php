<?php
/**
 * Bootstrap — 自动加载 + 路径与数据装载。
 * 律诗习作助手（平水韵逐字平仄 / 押韵 / 粘对 / 孤平 / 三平尾 / 拗救 / 邻韵）。
 */

declare(strict_types=1);

define('LISHI_ROOT', dirname(__DIR__));
define('LISHI_DATA', LISHI_ROOT . '/data');

spl_autoload_register(function (string $class): void {
    $prefix = 'Lishi\\';
    if (str_starts_with($class, $prefix)) {
        $rel = str_replace('\\', '/', substr($class, strlen($prefix)));
        $file = LISHI_ROOT . '/src/' . $rel . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});

function lishi_json(string $path): array
{
    $raw = file_get_contents($path);
    if ($raw === false) {
        throw new RuntimeException("无法读取数据文件: {$path}");
    }
    try {
        return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        throw new RuntimeException("JSON 解析失败 {$path}: " . $e->getMessage());
    }
}

/** 全角/半角标点与空白之外的汉字判定（CJK 统一表意文字基本区）。 */
function lishi_is_han(string $ch): bool
{
    return preg_match('/^[\x{4e00}-\x{9fff}]$/u', $ch) === 1;
}

/** 取字符串中的全部汉字。 */
function lishi_han_chars(string $s): array
{
    preg_match_all('/[\x{4e00}-\x{9fff}]/u', $s, $m);
    return $m[0];
}
