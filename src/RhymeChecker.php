<?php
/**
 * RhymeChecker — 韵脚归属、押韵判定与邻韵借用标注。
 *
 * 目标韵部来源：会员指定（--yun / API yun）优先；否则按全部韵脚字在
 * 平水韵中的平声韵归属投票推断（偶数句韵脚权重为准）。
 * 每个韵脚逐字给出韵部；与目标同部为“押韵”，同邻韵聚类而异部为
 * “邻韵借用”（首句单独标为孤雁出群），跨聚类为“出韵”。
 */

declare(strict_types=1);

namespace Lishi;

class RhymeChecker
{
    /**
     * 推断目标韵部 id。
     * @param int[] $rhymeIndexes
     */
    public function inferTarget(Poem $poem, array $rhymeIndexes, ?array $hintYun): ?string
    {
        if ($hintYun !== null) {
            return $hintYun['id'];
        }
        $votes = [];
        foreach ($rhymeIndexes as $i) {
            $line = $poem->lines[$i] ?? null;
            if (!$line) {
                continue;
            }
            $last = $line->lastMark();
            if (!$last) {
                continue;
            }
            // 用该字全部平声读音投票（二读字可能跨韵，如“簪”“台”“难”）
            $pingYuns = [];
            foreach (Yunshu::readings($last->ch) as $r) {
                if ($r['cat'] === 'ping') {
                    $pingYuns[$r['yun']] = true;
                }
            }
            // 兜底：当前解析结果
            if ($last->tone === 'P' && $last->yun !== '') {
                $pingYuns[$last->yun] = true;
            }
            foreach (array_keys($pingYuns) as $yid) {
                $votes[$yid] = ($votes[$yid] ?? 0) + 1;
            }
        }
        if (!$votes) {
            return null;
        }
        arsort($votes);
        return array_key_first($votes);
    }

    /**
     * 分类全部韵脚（调用前需先用 target 对韵脚做二次解析）。
     * @param int[] $rhymeIndexes
     */
    public function classify(Poem $poem, array $rhymeIndexes, string $targetYun): array
    {
        $target = Yunshu::yunById($targetYun);
        $table = [];
        $issues = [];
        $same = 0;
        $lin = 0;
        $out = 0;
        $ze = 0;

        foreach ($rhymeIndexes as $pos => $i) {
            $line = $poem->lines[$i];
            $mark = $line->lastMark();
            $row = [
                'line' => $i + 1,
                'char' => $mark?->ch ?? '',
                'tone' => $mark?->tone ?? '?',
                'cat' => $mark?->cat ?? '',
                'yun' => $mark?->yun ?? '',
                'yunLabel' => $mark?->yun ? Yunshu::yunFull($mark->yun) : null,
                'status' => 'unknown',
                'detail' => '',
            ];

            if (!$mark || $mark->tone === '?') {
                $row['status'] = 'unknown';
                $row['detail'] = '韵脚字未能判定';
                $table[] = $row;
                continue;
            }

            if ($mark->tone !== 'P') {
                $ze++;
                $row['status'] = 'rhyme_ze';
                $row['detail'] = '韵脚「' . $mark->ch . '」在平水韵为' . $this->catName($mark->cat) .
                    '（仄声），平韵律诗韵脚须平声';
                $issues[] = $this->issue('rhyme_ze', 'error', 16, $i, $row['detail']);
                $table[] = $row;
                continue;
            }

            if ($mark->yun === $targetYun) {
                $same++;
                $row['status'] = 'same';
                $row['detail'] = '同属' . ($target['full'] ?? $targetYun) . '，押韵';
            } elseif (Yunshu::isLinYun($mark->yun, $targetYun)) {
                $lin++;
                $isFirst = $i === 0;
                $clusterName = Yunshu::clusterName(Yunshu::clusterId($targetYun));
                if ($isFirst) {
                    $row['status'] = 'linyun_first';
                    $row['detail'] = '首句韵脚「' . $mark->ch . '」属' . Yunshu::yunFull($mark->yun) .
                        '，与主韵' . ($target['full'] ?? $targetYun) . '同属邻韵聚类「' . $clusterName .
                        '」——首句借邻韵（孤雁出群格），常见允许，单独标注';
                    $issues[] = $this->issue('linyun_first', 'info', 0, $i, $row['detail']);
                } else {
                    $row['status'] = 'linyun_even';
                    $row['detail'] = '韵脚「' . $mark->ch . '」属' . Yunshu::yunFull($mark->yun) .
                        '，与主韵' . ($target['full'] ?? $targetYun) . '为邻韵（' . $clusterName .
                        '）借用；偶数句借邻韵严格说属借韵/出韵，建议斟酌';
                    $issues[] = $this->issue('linyun_even', 'warn', 7, $i, $row['detail']);
                }
            } else {
                $out++;
                $row['status'] = 'chuyun';
                $row['detail'] = '韵脚「' . $mark->ch . '」属' . Yunshu::yunFull($mark->yun) .
                    '，与主韵' . ($target['full'] ?? $targetYun) . '不同部且非邻韵，属出韵';
                $issues[] = $this->issue('chuyun', 'error', 14, $i, $row['detail']);
            }
            $table[] = $row;
        }

        return [
            'targetYun' => $targetYun,
            'targetLabel' => $target['full'] ?? $targetYun,
            'table' => $table,
            'issues' => $issues,
            'counts' => ['same' => $same, 'lin' => $lin, 'out' => $out, 'ze' => $ze, 'total' => count($rhymeIndexes)],
            'rhymeOk' => $out === 0 && $ze === 0 && !array_filter($issues, fn($x) => $x['code'] === 'linyun_even'),
        ];
    }

    private function catName(string $cat): string
    {
        return ['ping' => '平声', 'shang' => '上声', 'qu' => '去声', 'ru' => '入声', 'modern' => '今音'][$cat] ?? $cat;
    }

    private function issue(string $code, string $severity, int $weight, ?int $line, string $message): array
    {
        return ['code' => $code, 'severity' => $severity, 'weight' => $weight,
            'line' => $line, 'lineNo' => $line !== null ? $line + 1 : null, 'message' => $message];
    }
}
