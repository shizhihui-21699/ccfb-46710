#!/usr/bin/env php
<?php
/**
 * lvshi — 律诗习作助手命令行。
 *
 * 用法：
 *   php bin/lvshi.php demo [checks|gen] [--json] [--no-color]
 *       演示七首容易判错的名诗（入声/多音字/拗救/邻韵）+ 一次生成排序演示
 *   php bin/lvshi.php check (--poem "诗" | --file 路径 | 标准输入) [--yun 韵部] [--json]
 *       检查会员贴入的诗作
 *   php bin/lvshi.php generate --topic 题目 [--yun 韵部] [--count 4] [--form lü7|lü5|jue7|jue5] [--json]
 *       本地模拟模型一次生成多首候选并排序
 *   php bin/lvshi.php yunbu
 *       列出平水韵 106 部与邻韵聚类
 *   php bin/lvshi.php serve [--port 8000]
 *       启动本地 Web 服务（API + 页面）
 */

declare(strict_types=1);

require dirname(__DIR__) . '/src/Bootstrap.php';

use Lishi\Pipeline;
use Lishi\Report;
use Lishi\Yunshu;

$args = array_slice($argv, 1);
$command = $args[0] ?? 'demo';
$rest = array_slice($args, 1);

function parse_flags(array $rest): array
{
    $opts = ['pos' => [], 'flags' => []];
    for ($i = 0; $i < count($rest); $i++) {
        $a = $rest[$i];
        if (str_starts_with($a, '--')) {
            $key = substr($a, 2);
            if (str_contains($key, '=')) {
                [$k, $v] = explode('=', $key, 2);
                $opts['flags'][$k] = $v;
            } elseif (isset($rest[$i + 1]) && !str_starts_with($rest[$i + 1], '--')) {
                $opts['flags'][$key] = $rest[$i + 1];
                $i++;
            } else {
                $opts['flags'][$key] = true;
            }
        } else {
            $opts['pos'][] = $a;
        }
    }
    return $opts;
}

$opts = parse_flags($rest);
$flags = $opts['flags'];
$asJson = isset($flags['json']);
$color = isset($flags['no-color']) ? false : (isset($flags['color']) ? true : null);
$report = new Report($color);

function out(string $s): void
{
    fwrite(STDOUT, $s);
}

switch ($command) {
    case 'yunbu':
        out($asJson ? json_encode(Yunshu::yunbu(), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n" : $report->renderYunbuList());
        exit(0);

    case 'check':
        $poemText = '';
        if (!empty($flags['poem'])) {
            $poemText = (string)$flags['poem'];
        } elseif (!empty($flags['file'])) {
            $path = (string)$flags['file'];
            if (!is_file($path)) {
                fwrite(STDERR, "文件不存在：{$path}\n");
                exit(2);
            }
            $poemText = file_get_contents($path) ?: '';
        } elseif (!stream_isatty(STDIN)) {
            $poemText = stream_get_contents(STDIN) ?: '';
        }
        if (trim($poemText) === '') {
            fwrite(STDERR, "请用 --poem、--file 或标准输入提供诗作。\n示例：php bin/lvshi.php check --poem \"国破山河在，城春草木深。……\"\n");
            exit(2);
        }
        $yun = isset($flags['yun']) && $flags['yun'] !== true ? (string)$flags['yun'] : null;
        $result = Pipeline::check($poemText, $yun);
        if ($asJson) {
            out(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n");
            exit(!$result['ok'] || ($result['meter']['hasError'] ?? false) ? 1 : 0);
        }
        if (!$result['ok']) {
            out($report->renderCheck($result));
            exit(1);
        }
        out($report->renderCheck($result));
        exit($result['meter']['hasError'] ? 1 : 0);

    case 'generate':
        $topic = isset($flags['topic']) && $flags['topic'] !== true ? (string)$flags['topic'] : '秋江夜泊';
        $yun = isset($flags['yun']) && $flags['yun'] !== true ? (string)$flags['yun'] : 'XP7';
        $count = (int)($flags['count'] ?? 4);
        $form = isset($flags['form']) && $flags['form'] !== true ? (string)$flags['form'] : 'lü7';
        $g = Pipeline::generate($topic, $yun, $count, $form);
        if ($asJson) {
            out(json_encode($g, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n");
            exit(0);
        }
        $topicMatch = \Lishi\Relevance::matchTopic($topic);
        out($report->renderGenerate($g, $topicMatch));
        exit(0);

    case 'demo':
        $mode = $opts['pos'][0] ?? 'all';
        $demoData = lishi_json(LISHI_DATA . '/demo_poems.json');
        $failures = 0;

        if ($mode === 'all' || $mode === 'checks') {
            out($report->line($report->c('════════ 第一部分：容易判错的名诗检查演示 ════════', '1;36')));
            out($report->line('说明：以下七首均为传世名作，集中覆盖入声今读平、多音字按义判音、拗救/特定拗句、邻韵借用。'));
            out($report->line(''));
            foreach ($demoData['poems'] as $idx => $p) {
                $r = Pipeline::check($p['text'], null);
                $yunOk = $r['ok'] && ($r['yun']['id'] ?? null) === $p['expectYun'];
                if (!$yunOk) {
                    $failures++;
                }
                $expectLabel = Yunshu::yunFull($p['expectYun']);
                $meta = [
                    'title' => $p['title'], 'author' => $p['author'], 'dynasty' => $p['dynasty'],
                    'highlights' => $p['highlights'],
                    'expectYun' => $p['expectYun'], 'expectYunLabel' => $expectLabel, 'expectYunOk' => $yunOk,
                ];
                if ($asJson) {
                    out(json_encode(['demo' => $p['id'], 'expectYun' => $p['expectYun'], 'yunMatch' => $yunOk, 'check' => $r],
                        JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n");
                } else {
                    out($report->renderCheck($r, $meta));
                    out($report->hr('═'));
                }
            }
            if (!$asJson) {
                out($report->line($report->c(sprintf('  七首演示诗韵部推断核对：%s（失败 %d）',
                    $failures === 0 ? '全部与预期一致' : '存在不一致', $failures), $failures === 0 ? '32;1' : '31;1')));
                out($report->line(''));
            }
        }

        if ($mode === 'all' || $mode === 'gen') {
            $topic = '秋江夜泊';
            $g = Pipeline::generate($topic, 'XP7', 5, 'lü7');
            if ($asJson) {
                out(json_encode($g, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n");
            } else {
                out($report->line($report->c('════════ 第二部分：题目+韵部 → 本地模拟模型一次生成多首并排序 ════════', '1;36')));
                out($report->renderGenerate($g, \Lishi\Relevance::matchTopic($topic)));
            }
        }

        exit($failures > 0 ? 1 : 0);

    case 'serve':
        $port = (int)($flags['port'] ?? 8000);
        $router = LISHI_ROOT . '/public/router.php';
        $cmd = sprintf('php -S 127.0.0.1 %d %s', $port, escapeshellarg($router));
        fwrite(STDOUT, "启动律诗助手 Web 服务：http://127.0.0.1:{$port}\n按 Ctrl+C 停止。\n");
        passthru($cmd, $code);
        exit($code);

    default:
        fwrite(STDERR, "未知命令：{$command}\n");
        fwrite(STDERR, "可用命令：demo | check | generate | yunbu | serve\n");
        exit(2);
}
