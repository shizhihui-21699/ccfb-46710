<?php
/**
 * Report — 命令行文本报告渲染（可选 ANSI 颜色）。
 * 同时提供给 CLI demo / check / generate 使用；JSON 输出由入口直接 json_encode。
 */

declare(strict_types=1);

namespace Lishi;

class Report
{
    private bool $color;

    public function __construct(?bool $color = null)
    {
        if ($color === null) {
            $color = getenv('NO_COLOR') === false && function_exists('stream_isatty') && stream_isatty(STDOUT);
        }
        $this->color = (bool)$color;
    }

    public function c(string $s, string $code): string
    {
        return $this->color ? "\033[{$code}m{$s}\033[0m" : $s;
    }

    /** 按显示宽度（汉字占 2）右侧补空格到 $width。 */
    private function cell(string $s, int $width = 4): string
    {
        $w = mb_strwidth($s);
        return $s . str_repeat(' ', max(0, $width - $w));
    }

    public function line(string $s = ''): string
    {
        return $s . "\n";
    }

    public function hr(string $ch = '─', int $n = 72): string
    {
        return $this->c(str_repeat($ch, $n), '90') . "\n";
    }

    /** 单首检查报告。$meta: title/author/dynasty/highlights/expectYunOk */
    public function renderCheck(array $r, array $meta = []): string
    {
        $out = '';
        $title = trim(($meta['dynasty'] ?? '') . ($meta['author'] ?? '') !== ''
            ? ($meta['dynasty'] ?? '') . '·' . ($meta['author'] ?? '') . ' ' . ($meta['title'] ?? '')
            : ($meta['title'] ?? '会员诗作'));
        $head = '『' . ($meta['title'] ?? '诗作检查') . '』';
        if (!empty($meta['author'])) {
            $head .= '  ' . ($meta['dynasty'] ?? '') . ' ' . $meta['author'];
        }
        $out .= $this->line($this->c($head, '1;36'));
        if (!empty($meta['highlights'])) {
            foreach ($meta['highlights'] as $h) {
                $out .= $this->line('  ◆ ' . $h);
            }
        }
        if (!$r['ok']) {
            return $out . $this->c('  ✗ ' . $r['error'], '31') . "\n";
        }

        $score = $r['score']['score'];
        $scoreColor = $score >= 95 ? '32' : ($score >= 80 ? '33' : '31');
        $out .= $this->line(sprintf('  体裁：%s（%d 句，每句 %d 字）   格律得分：%s   判定：%s',
            $r['form'], $r['lineCount'], $r['lineLength'],
            $this->c((string)$score, $scoreColor . ';1'),
            $this->c($r['verdict'], $scoreColor)));
        $yun = $r['yun'];
        $yunSrc = $yun['specified'] ? '会员指定' : '按韵脚自动推断';
        $out .= $this->line('  韵部：' . ($yun['label'] ?? '—') . '（' . $yunSrc . '）'
            . (isset($meta['expectYun']) ? '   预期：' . ($meta['expectYunLabel'] ?? $meta['expectYun']) : ''));
        if (isset($meta['expectYunOk'])) {
            $out .= $this->line('  韵部推断核对：' . ($meta['expectYunOk']
                ? $this->c('✓ 与预期一致', '32') : $this->c('✗ 与预期不符', '31')));
        }
        $out .= $this->hr();

        // 逐字平仄
        $rescuedKeyMap = []; // "句序号:关键位" => 救法
        foreach ($r['meter']['rescues'] as $rs) {
            if ($rs['kind'] === 'duiju' && !empty($rs['lines'])) {
                $pos = $r['lineLength'] === 7 ? 6 : 4;
                $rescuedKeyMap[$rs['lines'][0] . ':' . $pos] = '对句相救';
            } elseif ($rs['kind'] === 'special' && !empty($rs['line'])) {
                $pos = $r['lineLength'] === 7 ? 6 : 4;
                $rescuedKeyMap[$rs['line'] . ':' . $pos] = '特定变格';
            }
        }
        foreach ($r['lines'] as $li => $ld) {
            $an = $ld['analysis'];
            $out .= $this->line($this->c(sprintf('  第%d句  %s   谱型 %s（%s）',
                $li + 1, $ld['text'], $an['type'], $an['typeName']), '1'));

            $charRow = '    ';
            $toneRow = '    ';
            $markRow = '    ';
            $marks = [];
            foreach ($ld['chars'] as $cm) {
                $charRow .= $this->cell($cm['ch']);
                $toneChar = $cm['tone'] === 'P' ? '平' : ($cm['tone'] === 'Z' ? '仄' : '?');
                $toneCell = $this->cell($toneChar);
                $toneRow .= $this->c($toneCell, $cm['tone'] === 'P' ? '36' : ($cm['tone'] === 'Z' ? '31' : '33'));
                $tag = '';
                if ($cm['modernFlatRusheng']) {
                    $tag = '入!';
                } elseif ($cm['cat'] === 'ru') {
                    $tag = '入';
                } elseif ($cm['confidence'] === 'rule') {
                    $tag = '义';
                } elseif ($cm['tone'] === '?') {
                    $tag = '?';
                }
                $markRow .= $this->cell($tag);
                if ($cm['cat'] === 'ru' || $cm['confidence'] === 'rule' || $cm['modernFlatRusheng'] || $cm['tone'] === '?') {
                    $marks[] = $cm;
                }
            }
            $out .= $this->line(rtrim($charRow));
            $out .= $this->line(rtrim($toneRow));
            if (trim($markRow) !== '') {
                $out .= $this->line($this->c(rtrim($markRow), '33'));
            }

            // 关键位核对
            $keyIdx = $r['lineLength'] === 7 ? [1, 3, 5] : [1, 3];
            $keyParts = [];
            foreach ($keyIdx as $ki) {
                $cm = $ld['chars'][$ki];
                $want = $an['expected'][$ki];
                $ok = $cm['tone'] === $want;
                $rescueLabel = $rescuedKeyMap[($li + 1) . ':' . ($ki + 1)] ?? null;
                if ($ok) {
                    $mark = $this->c('✓', '32');
                } elseif ($rescueLabel !== null) {
                    $mark = $this->c('拗·' . $rescueLabel . '✓', '32');
                } else {
                    $mark = $this->c('✗(应' . ($want === 'P' ? '平' : '仄') . ')', '31');
                }
                $keyParts[] = sprintf('第%d字%s=%s%s', $ki + 1, $cm['ch'],
                    $cm['tone'] === 'P' ? '平' : '仄', $mark);
            }
            $out .= $this->line('    关键位：' . implode('  ', $keyParts));

            // 行级结论
            $notes = [];
            if (!empty($an['special'])) {
                $notes[] = $this->c('特定拗句（合格变格）', '32');
            }
            if (($an['guping'] ?? null) === 'rescued') {
                $notes[] = $this->c('孤平拗救成立', '32');
            }
            if (!empty($an['sanping'])) {
                $notes[] = $this->c('三平尾', '31');
            }
            foreach ($an['keyDiffs'] as $kd) {
                $covered = false;
                foreach ($r['meter']['rescues'] as $rs) {
                    if (($rs['line'] ?? null) === $li + 1 || in_array($li + 1, $rs['lines'] ?? [], true)) {
                        $covered = true;
                    }
                }
                if (!$covered && empty($an['special'])) {
                    $notes[] = $this->c(sprintf('第%d字关键位拗（应%s实%s）', $kd['pos'],
                        $kd['expected'] === 'P' ? '平' : '仄', $kd['actual'] === 'P' ? '平' : '仄'), '33');
                }
            }
            if ($notes) {
                $out .= $this->line('    ' . implode('；', $notes));
            }
            $out .= $this->line('');
        }

        // 逐字难点（入声今平 / 词义判音）
        $difficult = [];
        foreach ($r['lines'] as $ld) {
            foreach ($ld['chars'] as $cm) {
                $yunFull = $cm['yunLabel'] ?? '';
                if ($cm['modernFlatRusheng']) {
                    $modernToneName = ['', '阴平', '阳平', '上声', '去声'][($cm['modern']['tone'] ?? 0)] ?? '?';
                    $difficult[] = $this->c(sprintf('「%s」%s，今读 %s（%s）——古音判仄，不按今平',
                        $cm['ch'], $yunFull, $cm['modern']['py'] ?? '?', $modernToneName), '33');
                } elseif ($cm['cat'] === 'ru' && $cm['confidence'] !== 'rule') {
                    $difficult[] = sprintf('「%s」%s，判仄', $cm['ch'], $yunFull);
                } elseif ($cm['confidence'] === 'rule' && $cm['label']) {
                    $difficult[] = $this->c('「' . $cm['ch'] . '」按词义：' . $cm['label'], '35');
                }
            }
        }
        if ($difficult) {
            $out .= $this->line($this->c('  ▶ 逐字判音要点', '1;36'));
            foreach (array_unique($difficult) as $d) {
                $out .= $this->line('    · ' . $d);
            }
            $out .= $this->line('');
        }

        // 押韵表
        if (!empty($r['rhyme']['table'])) {
            $out .= $this->line($this->c('  ▶ 押韵检查（主韵：' . ($r['yun']['label'] ?? '') . '）', '1;36'));
            $parts = [];
            foreach ($r['rhyme']['table'] as $row) {
                $tag = match ($row['status']) {
                    'same' => $this->c($row['char'] . '·' . $row['yunLabel'], '32'),
                    'linyun_first' => $this->c($row['char'] . '·' . $row['yunLabel'] . '〔首句邻韵〕', '33'),
                    'linyun_even' => $this->c($row['char'] . '·' . $row['yunLabel'] . '〔邻韵借用〕', '33'),
                    'chuyun' => $this->c($row['char'] . '·' . ($row['yunLabel'] ?? '?') . '〔出韵〕', '31'),
                    'rhyme_ze' => $this->c($row['char'] . '〔韵脚仄声〕', '31'),
                    default => $row['char'],
                };
                $parts[] = 'L' . $row['line'] . ':' . $tag;
            }
            $out .= $this->line('    ' . implode('  ', $parts));
            foreach ($r['rhyme']['table'] as $row) {
                if (in_array($row['status'], ['linyun_first', 'linyun_even', 'chuyun', 'rhyme_ze'], true)) {
                    $out .= $this->line('    · ' . $row['detail']);
                }
            }
            $out .= $this->line('');
        }

        // 拗救 / 变格说明
        if (!empty($r['meter']['rescues'])) {
            $out .= $this->line($this->c('  ▶ 拗救与变格识别（不误判）', '1;36'));
            foreach ($r['meter']['rescues'] as $rs) {
                $out .= $this->line('    ✓ ' . $this->c($rs['message'], '32'));
            }
            $out .= $this->line('');
        }

        // 问题清单
        if (!empty($r['issues'])) {
            $out .= $this->line($this->c('  ▶ 格律问题', '1;31'));
            foreach ($r['issues'] as $iss) {
                $icon = $iss['severity'] === 'error' ? '✗' : ($iss['severity'] === 'warn' ? '⚠' : '◇');
                $col = $iss['severity'] === 'error' ? '31' : ($iss['severity'] === 'warn' ? '33' : '36');
                $out .= $this->line('    ' . $this->c($icon . ' [' . $iss['code'] . '] ' . $iss['message'], $col));
            }
            $out .= $this->line('');
        } else {
            $out .= $this->line($this->c('  ✓ 押韵、粘对、关键位平仄、孤平、三平尾均通过；拗救/变格已正确识别。', '32'));
            $out .= $this->line('');
        }
        return $out;
    }

    /** 生成结果排序总览。 */
    public function renderGenerate(array $g, ?array $topicMatch = null): string
    {
        $out = '';
        $out .= $this->line($this->c('本地模拟模型 ' . $g['model'] . ' ｜ 题目：' . $g['topicInput'] .
            ' ｜ 韵部：' . $g['yun']['full'] . ' ｜ 体裁：' . $g['form'], '1;36'));
        if ($topicMatch) {
            $out .= $this->line('  题意主题匹配：' . $topicMatch['name'] . '（本地词库）');
        }
        $out .= $this->hr();
        foreach ($g['candidates'] as $c) {
            $check = $c['check'];
            $flagBits = [];
            foreach ($check['meter']['rescues'] as $rs) {
                $flagBits[] = $rs['kind'] === 'duiju' ? '含对句相救' : ($rs['kind'] === 'special' ? '含特定拗句' : '含孤平救');
            }
            foreach ($check['rhyme']['table'] as $row) {
                if ($row['status'] === 'linyun_first') {
                    $flagBits[] = '首句邻韵';
                } elseif ($row['status'] === 'linyun_even') {
                    $flagBits[] = '偶数句邻韵';
                } elseif ($row['status'] === 'chuyun') {
                    $flagBits[] = '出韵';
                }
            }
            $issueCount = count(array_filter($check['issues'], fn($i) => $i['severity'] !== 'info'));
            $flagBits[] = $issueCount === 0 ? '无实质缺陷' : "问题×{$issueCount}";

            $out .= $this->line($this->c(sprintf('  #%d  [%s]  综合 %d ｜ 格律 %d ｜ 相关度 %d',
                $c['rank'], $c['strategyLabel'], $c['totalScore'], $c['meterScore'], $c['relevanceScore']), '1'));
            $out .= $this->line('       标签：' . implode('、', array_unique($flagBits)));
            foreach (preg_split('/\n/', $c['poem']) ?: [] as $pl) {
                $out .= $this->line('       ' . $pl);
            }
            $relEv = array_slice($c['relevance']['evidence'], 0, 3);
            if ($relEv) {
                $out .= $this->line('       相关度依据：' . implode('；', $relEv));
            }
            $out .= $this->line('');
        }
        // 榜首完整逐字报告
        $top = $g['candidates'][0] ?? null;
        if ($top) {
            $out .= $this->hr('=');
            $out .= $this->line($this->c('  榜首候选逐字格律报告', '1;36'));
            $out .= $this->renderCheck($top['check'], ['title' => '生成候选 #' . $top['rank'] . '（' . $top['strategyLabel'] . '）']);
        }
        return $out;
    }

    public function renderYunbuList(): string
    {
        $out = $this->line($this->c('平水韵 106 部（押韵用平声 30 部）', '1;36'));
        foreach (['上平', '下平', '上声', '去声', '入声'] as $sec) {
            $items = array_filter(Yunshu::yuns(), fn($y) => $y['sec'] === $sec);
            $names = array_map(fn($y) => $y['full'] . '(' . $y['id'] . ')', $items);
            $out .= $this->line('  ' . $sec . "：" . implode('、', $names));
        }
        $out .= $this->line('');
        $out .= $this->line('邻韵聚类（邻韵借用判定依据）：');
        foreach (Yunshu::yunbu()['clusters'] as $cl) {
            $labels = array_map(fn($id) => Yunshu::yunFull($id), $cl['yuns']);
            $out .= $this->line('  · ' . $cl['name'] . '：' . implode('、', $labels));
        }
        return $out;
    }
}
