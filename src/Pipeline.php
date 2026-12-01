<?php
/**
 * Pipeline — 助手主流程：
 *   check()    解析贴入诗作 → 推断谱式 → 押韵检查 → 逐字平仄/粘对/孤平/三平尾/拗救 → 评分
 *   generate() 本地模拟模型一次产出多首候选 → 逐首检查 → 本地相关度 → 综合排序
 */

declare(strict_types=1);

namespace Lishi;

use Lishi\Model\MockModelService;

class Pipeline
{
    public static function check(string $text, ?string $yunInput = null): array
    {
        $parser = new PoemParser();
        $poem = $parser->parse($text);

        if ($poem->lineCount === 0) {
            return ['ok' => false, 'error' => '未从输入中识别到五言或七言诗句（每句需为 5 或 7 个汉字，标题/作者行会自动忽略）'];
        }

        $seqInfo = MeterPatterns::inferSequence($poem);
        $rhymeIndexes = MeterPatterns::rhymeLineIndexes($seqInfo['seq'], $poem->charLen);

        $hintYun = $yunInput !== null && trim($yunInput) !== '' ? Yunshu::resolveYunInput($yunInput) : null;
        $rhymeChecker = new RhymeChecker();
        $targetYun = $rhymeChecker->inferTarget($poem, $rhymeIndexes, $hintYun);
        if ($targetYun === null) {
            $targetYun = $hintYun['id'] ?? '';
        }

        // 韵脚二次解析（韵脚从韵）
        if ($targetYun !== '') {
            $parser->reresolveRhymePositions($poem, $targetYun, $rhymeIndexes);
        }

        $rhyme = $targetYun !== ''
            ? $rhymeChecker->classify($poem, $rhymeIndexes, $targetYun)
            : ['targetYun' => null, 'targetLabel' => null, 'table' => [], 'issues' => [],
               'counts' => ['same' => 0, 'lin' => 0, 'out' => 0, 'ze' => 0, 'total' => 0], 'rhymeOk' => false];

        $meter = (new MeterAnalyzer())->analyze($poem, $seqInfo);
        $issues = array_merge($rhyme['issues'], $meter['issues']);
        $score = Scorer::meterScore($issues, $poem);

        $annotatedLines = [];
        foreach ($poem->lines as $i => $line) {
            $annotatedLines[] = [
                'text' => $line->text,
                'chars' => array_map(fn(ResolvedChar $m) => $m->toArray(), $line->marks),
                'analysis' => $meter['lines'][$i] ?? null,
            ];
        }

        $result = [
            'ok' => true,
            'form' => $poem->formLabel,
            'lineLength' => $poem->charLen,
            'lineCount' => $poem->lineCount,
            'sequence' => $seqInfo,
            'yun' => [
                'id' => $rhyme['targetYun'] ?? $targetYun,
                'label' => $rhyme['targetLabel'] ?? ($targetYun ? Yunshu::yunFull($targetYun) : null),
                'specified' => $hintYun !== null,
            ],
            'rhyme' => $rhyme,
            'meter' => $meter,
            'issues' => $issues,
            'score' => $score,
            'verdict' => Scorer::verdict(['issues' => $issues]),
            'lines' => $annotatedLines,
        ];
        return $result;
    }

    /**
     * 生成多首候选并排序。
     * @return array{model:string,topic:?array,yun:array,form:string,candidates:array}
     */
    public static function generate(string $topic, ?string $yunInput, int $count = 4, string $form = 'lü7'): array
    {
        $model = new MockModelService();
        $resp = $model->generate([
            'topic' => $topic,
            'yun' => $yunInput ?? 'XP7',
            'count' => $count,
            'form' => $form,
        ]);

        $topicMatch = Relevance::matchTopic($topic);
        $ranked = [];
        foreach ($resp['candidates'] as $cand) {
            $check = self::check($cand['poem'], $resp['yun']['id']);
            $rel = Relevance::scorePoem($cand['poem'], $topicMatch);
            $total = Scorer::total($check['score']['score'], $rel['score']);
            $ranked[] = [
                'strategy' => $cand['strategy'],
                'strategyLabel' => $cand['label'],
                'seed' => $cand['seed'],
                'poem' => $cand['poem'],
                'meterScore' => $check['score']['score'],
                'relevanceScore' => $rel['score'],
                'totalScore' => $total,
                'relevance' => $rel,
                'check' => $check,
            ];
        }

        usort($ranked, function (array $a, array $b): int {
            if ($b['totalScore'] !== $a['totalScore']) {
                return $b['totalScore'] <=> $a['totalScore'];
            }
            if ($b['meterScore'] !== $a['meterScore']) {
                return $b['meterScore'] <=> $a['meterScore'];
            }
            return $b['relevanceScore'] <=> $a['relevanceScore'];
        });
        foreach ($ranked as $i => &$r) {
            $r['rank'] = $i + 1;
        }
        unset($r);

        return [
            'model' => $resp['model'],
            'topicInput' => $resp['topicInput'],
            'topicMatch' => $resp['topicMatch'],
            'yun' => $resp['yun'],
            'form' => $form,
            'candidates' => $ranked,
        ];
    }
}
