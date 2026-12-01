<?php
/**
 * MeterAnalyzer — 逐句平仄比对、粘对校验、孤平/三平尾检测、拗救识别。
 *
 * 设计原则：
 *  - 关键位（五言二四、七言二四六）必须合谱；非关键位允许“一三五不论”；
 *  - 已认可的合法变格/拗救不计缺陷：
 *      1) 特定拗句：五言“平平仄平仄”、七言“仄仄平平仄平仄”（鲤鱼翻波）；
 *      2) 孤平本句自救：五言“仄平平仄平”、七言“仄仄仄平平仄平”；
 *      3) 对句相救：出句 A 型末关键位拗仄，对句 B 型相应位以平救（如
 *         “野火烧不尽 / 春风吹又生”）。
 *  - 其余关键位偏离记为“拗而未救”，并派生失对/失粘问题（根因不重复扣分）。
 */

declare(strict_types=1);

namespace Lishi;

class MeterAnalyzer
{
    /**
     * @param array{seq:array<int,string>,l1Type:string,firstRhyme:bool,startTone:string} $seqInfo
     */
    public function analyze(Poem $poem, array $seqInfo): array
    {
        $seq = $seqInfo['seq'];
        $len = $poem->charLen ?: 5;
        $pats = MeterPatterns::patterns($len);
        $keys = MeterPatterns::keyIndexes($len);

        $lineAna = [];
        $issues = [];
        $rescues = [];

        foreach ($poem->lines as $i => $line) {
            $type = $seq[$i] ?? '?';
            $expected = $pats[$type] ?? str_repeat('?', $len);
            $actual = $line->toneVector();

            $la = [
                'index' => $i,
                'lineNo' => $i + 1,
                'text' => $line->text,
                'type' => $type,
                'typeName' => $this->typeName($type, $len),
                'expected' => $expected,
                'actual' => $actual,
                'keyDiffs' => [],
                'flexDiffs' => [],
                'flags' => [],
                'special' => false,
                'guping' => null,
                'sanping' => false,
                'notes' => [],
            ];

            foreach ($keys as $ki) {
                $at = $actual[$ki] ?? '?';
                if ($at !== '?' && $at !== $expected[$ki]) {
                    $la['keyDiffs'][] = ['idx' => $ki, 'pos' => $ki + 1, 'expected' => $expected[$ki], 'actual' => $at];
                }
            }
            for ($p = 0; $p < $len; $p++) {
                if (in_array($p, $keys, true)) {
                    continue;
                }
                $at = $actual[$p] ?? '?';
                if ($at !== '?' && $at !== $expected[$p]) {
                    $la['flexDiffs'][] = ['idx' => $p, 'pos' => $p + 1, 'expected' => $expected[$p], 'actual' => $at];
                }
            }

            // 特定拗句（合法变格）
            if ($type === 'C' && $this->isSpecialPattern($actual, $len)) {
                $la['special'] = true;
                $la['flags'][] = 'special';
                $la['notes'][] = $len === 7
                    ? '“仄仄平平仄平仄”为“仄仄平平平仄仄”的特定拗句（鲤鱼翻波），历来认可'
                    : '“平平仄平仄”为“平平平仄仄”的特定拗句（鲤鱼翻波），历来认可';
                $rescues[] = ['kind' => 'special', 'line' => $i + 1,
                    'message' => '第' . ($i + 1) . '句「' . $line->text . '」属特定拗句' .
                        ($len === 7 ? '（仄仄平平仄平仄）' : '（平平仄平仄）') . '，按常见格律视为合格变格'];
            }

            // 三平尾
            if (strlen($actual) === $len && $actual[$len - 1] === 'P'
                && $actual[$len - 3] === 'P' && $actual[$len - 2] === 'P' && $actual[$len - 1] === 'P') {
                $la['sanping'] = true;
                $la['flags'][] = 'sanpingwei';
                $issues[] = $this->issue('sanpingwei', 'error', 14, $i,
                    '第' . ($i + 1) . '句「' . $line->text . '」末三字皆平（三平尾/三平调），近体诗大忌');
            }

            // 孤平 / 孤平拗救（仅 B 型平起平收句）
            if ($type === 'B') {
                $gp = $this->checkGuping($actual, $len);
                if ($gp === 'unrescued') {
                    $la['guping'] = 'unrescued';
                    $la['flags'][] = 'guping';
                    $issues[] = $this->issue('guping', 'error', 16, $i,
                        '第' . ($i + 1) . '句「' . $line->text . '」犯孤平（' . $actual . '，韵脚外平声孤立且无救）');
                } elseif ($gp === 'rescued') {
                    $la['guping'] = 'rescued';
                    $la['flags'][] = 'guping_rescued';
                    $la['notes'][] = '孤平拗救成立（本句自救）';
                    $rescues[] = ['kind' => 'guping_benju', 'line' => $i + 1,
                        'message' => '第' . ($i + 1) . '句「' . $line->text . '」为孤平拗救句式（' . $actual .
                            '）：关键位合规且以平相救，判合格'];
                }
            }

            $lineAna[] = $la;
        }

        // ---- 对句相救（出句 A 末关键位拗，对句 B 相应位救）----
        $duiPairs = $this->duiPairs($poem->lineCount);
        $coveredKeys = []; // "lineIdx:keyIdx"
        foreach ($duiPairs as [$u, $v]) {
            if (!isset($lineAna[$u], $lineAna[$v])) {
                continue;
            }
            $U = $lineAna[$u];
            $V = $lineAna[$v];
            if ($U['type'] !== 'A' || $V['type'] !== 'B') {
                continue;
            }
            $aoIdx = $len === 7 ? 5 : 3;   // 末关键位：七言第6字 / 五言第4字
            $rescIdx = $len === 7 ? 4 : 2; // 救位：七言第5字 / 五言第3字
            $uAo = ($U['actual'][$aoIdx] ?? null) === 'Z' && ($pats['A'][$aoIdx] ?? null) === 'P';
            $vResc = ($V['actual'][$rescIdx] ?? null) === 'P' && ($pats['B'][$rescIdx] ?? null) === 'Z';
            if ($uAo && $vResc) {
                $U['flags'][] = 'ao_rescued_pair';
                $V['flags'][] = 'rescue_line';
                $coveredKeys[$u . ':' . $aoIdx] = true;
                $rescues[] = ['kind' => 'duiju', 'lines' => [$u + 1, $v + 1],
                    'message' => '第' . ($u + 1) . '句「' . $poem->lines[$u]->text . '」第' . ($aoIdx + 1) .
                        '字关键位拗（应平用仄），对句第' . ($v + 1) . '句「' . $poem->lines[$v]->text .
                        '」第' . ($rescIdx + 1) . '字以平相救——对句相救成立，两句均判合格'];
            }
        }

        // ---- 对（ couplet 内关键位平仄相反）----
        $dui = [];
        foreach ($duiPairs as [$u, $v]) {
            foreach ($keys as $ki) {
                $tu = $poem->lines[$u]->marks[$ki]->tone ?? '?';
                $tv = $poem->lines[$v]->marks[$ki]->tone ?? '?';
                $row = ['pair' => [$u + 1, $v + 1], 'pos' => $ki + 1, 'u' => $tu, 'v' => $tv, 'status' => 'ok'];
                if ($tu === '?' || $tv === '?') {
                    $row['status'] = 'unknown';
                    $dui[] = $row;
                    continue;
                }
                if ($tu !== $tv) {
                    $dui[] = $row; // 平仄相反，合“对”
                    continue;
                }
                // 同调：检查豁免
                $exempt = false;
                $reason = '';
                if (isset($coveredKeys[$u . ':' . $ki]) || isset($coveredKeys[$v . ':' . $ki])) {
                    $exempt = true;
                    $reason = '该关键位的拗已由对句相救覆盖';
                }
                $swapIdx = $len === 7 ? 5 : 3;
                foreach ([$u, $v] as $li) {
                    if (!empty($lineAna[$li]['special']) && $ki === $swapIdx) {
                        $exempt = true;
                        $reason = '特定拗句换位关键位，按变格处理';
                    }
                }
                $rootAo = false;
                foreach ([$u, $v] as $li) {
                    foreach ($lineAna[$li]['keyDiffs'] as $kd) {
                        if ($kd['idx'] === $ki) {
                            $rootAo = true;
                        }
                    }
                }
                if ($exempt) {
                    $row['status'] = 'exempt';
                    $row['reason'] = $reason;
                    $dui[] = $row;
                    continue;
                }
                if ($rootAo) {
                    $row['status'] = 'covered_by_ao';
                    $dui[] = $row;
                    continue; // 根因 ao_key 已记
                }
                $row['status'] = 'violation';
                $dui[] = $row;
                $issues[] = $this->issue('shidui', 'error', 6, $u,
                    '第' . ($u + 1) . '句与第' . ($v + 1) . '句第' . ($ki + 1) . '字平仄相同（' .
                    $tu . '/' . $tv . '），失对');
            }
        }

        // ---- 粘（邻联第二字同调：L2↔L3、L4↔L5、L6↔L7）----
        $nian = [];
        for ($a = 1; $a + 1 < $poem->lineCount; $a += 2) {
            $b = $a + 1;
            $ta = $poem->lines[$a]->marks[1]->tone ?? '?';
            $tb = $poem->lines[$b]->marks[1]->tone ?? '?';
            $row = ['pair' => [$a + 1, $b + 1], 'pos' => 2, 'a' => $ta, 'b' => $tb, 'status' => 'ok'];
            if ($ta === '?' || $tb === '?') {
                $row['status'] = 'unknown';
            } elseif ($ta === $tb) {
                $row['status'] = 'ok'; // 同调为粘
            } else {
                $rootAo = false;
                foreach ([$a, $b] as $li) {
                    foreach ($lineAna[$li]['keyDiffs'] as $kd) {
                        if ($kd['idx'] === 1) {
                            $rootAo = true;
                        }
                    }
                }
                if ($rootAo) {
                    $row['status'] = 'covered_by_ao';
                } else {
                    $row['status'] = 'violation';
                    $issues[] = $this->issue('zhanian', 'error', 5, $a,
                        '第' . ($a + 1) . '句与第' . ($b + 1) . '句第二字平仄相异（' . $ta . '/' . $tb . '），失粘');
                }
            }
            $nian[] = $row;
        }

        // ---- 未被救/变格覆盖的关键位拗 ----
        $swapIdx = $len === 7 ? 5 : 3;
        foreach ($lineAna as $la) {
            $i = $la['index'];
            foreach ($la['keyDiffs'] as $kd) {
                if (!empty($la['special']) && $kd['idx'] === $swapIdx) {
                    continue;
                }
                if (isset($coveredKeys[$i . ':' . $kd['idx']])) {
                    continue;
                }
                $issues[] = $this->issue('ao_key', 'warn', 5, $i,
                    '第' . ($i + 1) . '句「' . $la['text'] . '」第' . $kd['pos'] . '字关键位拗（应' .
                    $this->toneName($kd['expected']) . '用' . $this->toneName($kd['actual']) . '），且未见拗救');
            }
        }

        // ---- 未知字 ----
        $unknown = 0;
        foreach ($poem->lines as $line) {
            foreach ($line->marks as $m) {
                if ($m->tone === '?') {
                    $unknown++;
                }
            }
        }
        if ($unknown > 0) {
            $issues[] = $this->issue('unknown_char', 'warn', min(4, $unknown), null,
                "有 {$unknown} 个字不在韵书与拼音库中，平仄按未知处理，建议人工补韵");
        }

        return [
            'lines' => $lineAna,
            'dui' => $dui,
            'nian' => $nian,
            'rescues' => $rescues,
            'issues' => $issues,
            'unknownCount' => $unknown,
            'duiOk' => !in_array('shidui', array_column($issues, 'code'), true),
            'nianOk' => !in_array('zhanian', array_column($issues, 'code'), true),
            'gupingOk' => !in_array('guping', array_column($issues, 'code'), true),
            'sanpingOk' => !in_array('sanpingwei', array_column($issues, 'code'), true),
            'hasError' => count(array_filter($issues, fn($x) => $x['severity'] === 'error')) > 0,
        ];
    }

    /** 特定拗句签名：C 型的第 3/4（五言）或第 5/6（七言）字平仄互换。 */
    private function isSpecialPattern(string $act, int $len): bool
    {
        if (strlen($act) !== $len || str_contains($act, '?')) {
            return false;
        }
        if ($len === 5) {
            // ? P Z P Z （第二字关键位仍为平；末字仄收）
            return $act[1] === 'P' && $act[2] === 'Z' && $act[3] === 'P' && $act[4] === 'Z';
        }
        // 七言：? ? P P Z P Z（第4字关键位仍平，第6字换位为平）
        return $act[3] === 'P' && $act[4] === 'Z' && $act[5] === 'P' && $act[6] === 'Z';
    }

    /** 孤平判定：返回 unrescued / rescued / null（非 B 型或无此拗）。 */
    private function checkGuping(string $act, int $len): ?string
    {
        if (strlen($act) !== $len || substr($act, -1) !== 'P' || str_contains($act, '?')) {
            return null;
        }
        $aoIdx = $len === 7 ? 2 : 0;    // B 型首字（嵌入句首）
        $rescIdx = $len === 7 ? 4 : 2;  // 拗救位（B 型第三字）
        if (($act[$aoIdx] ?? '') !== 'Z') {
            return null;
        }
        return ($act[$rescIdx] ?? '') === 'P' ? 'rescued' : 'unrescued';
    }

    /** @return array<int, array{0:int,1:int}> 对句行对（0 基） */
    private function duiPairs(int $lineCount): array
    {
        $pairs = [];
        for ($i = 0; $i + 1 < $lineCount; $i += 2) {
            $pairs[] = [$i, $i + 1];
        }
        return $pairs;
    }

    private function typeName(string $type, int $len): string
    {
        $names5 = ['A' => '仄仄平平仄', 'B' => '平平仄仄平', 'C' => '平平平仄仄', 'D' => '仄仄仄平平'];
        $names7 = ['A' => '平平仄仄平平仄', 'B' => '仄仄平平仄仄平', 'C' => '仄仄平平平仄仄', 'D' => '平平仄仄仄平平'];
        return ($len === 7 ? $names7 : $names5)[$type] ?? $type;
    }

    private function toneName(string $t): string
    {
        return $t === 'P' ? '平' : ($t === 'Z' ? '仄' : '未知');
    }

    private function issue(string $code, string $severity, int $weight, ?int $line, string $message): array
    {
        return ['code' => $code, 'severity' => $severity, 'weight' => $weight,
            'line' => $line, 'lineNo' => $line !== null ? $line + 1 : null, 'message' => $message];
    }
}
