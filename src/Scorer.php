<?php
/**
 * Scorer — 格律得分（0-100）。
 * 扣分只来自未被拗救/变格覆盖的实质问题；info 级（如首句邻韵标注）不扣分。
 * 另输出分项，便于报告与排序解释。
 */

declare(strict_types=1);

namespace Lishi;

class Scorer
{
    public static function meterScore(array $allIssues, Poem $poem): array
    {
        $deduction = 0;
        $byCode = [];
        foreach ($allIssues as $iss) {
            if (($iss['severity'] ?? 'error') === 'info') {
                continue;
            }
            $deduction += (int)($iss['weight'] ?? 0);
            $byCode[$iss['code']] = ($byCode[$iss['code']] ?? 0) + 1;
        }
        // 扣分封顶 92，保证有问题的诗仍有区分度且不为负
        $score = max(0, 100 - min(92, $deduction));

        // 分项（供 UI/报告）
        $rhymeDeduct = 0;
        $nianduiDeduct = 0;
        $specialDeduct = 0;
        foreach ($allIssues as $iss) {
            if (($iss['severity'] ?? 'error') === 'info') {
                continue;
            }
            $w = (int)($iss['weight'] ?? 0);
            if (in_array($iss['code'], ['chuyun', 'rhyme_ze', 'linyun_even'], true)) {
                $rhymeDeduct += $w;
            } elseif (in_array($iss['code'], ['shidui', 'zhanian', 'ao_key'], true)) {
                $nianduiDeduct += $w;
            } else {
                $specialDeduct += $w; // guping / sanpingwei / unknown
            }
        }
        return [
            'score' => $score,
            'deduction' => $deduction,
            'byCode' => $byCode,
            'sub' => [
                'rhyme' => max(0, 100 - min(100, $rhymeDeduct * 2)),
                'niandui' => max(0, 100 - min(100, $nianduiDeduct * 2)),
                'formal' => max(0, 100 - min(100, $specialDeduct * 2)),
            ],
        ];
    }

    /** 综合排序分：格律 60% + 题意相关度 40%（权重为常见做法，可在 Pipeline 调整）。 */
    public static function total(int $meter, int $relevance, float $meterWeight = 0.6): int
    {
        return (int)round($meter * $meterWeight + $relevance * (1 - $meterWeight));
    }

    public static function verdict(array $check): string
    {
        $issues = $check['issues'] ?? [];
        $errors = array_filter($issues, fn($i) => ($i['severity'] ?? 'error') === 'error');
        $warns = array_filter($issues, fn($i) => ($i['severity'] ?? 'error') === 'warn');
        if (!$errors && !$warns) {
            return '格律合格';
        }
        if (!$errors) {
            return '格律基本合格（有提示）';
        }
        return '格律有缺陷';
    }
}
