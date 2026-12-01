<?php
/**
 * Relevance — 本地题意相关度算法（无外部服务）。
 *
 * 三层信号加权（全部基于 data/topics.json 本地词库与字面匹配）：
 *   1) 主题扩展词命中（词库中与题目语义相关的二字/多字词在诗中出现）——最强信号；
 *   2) 主题字覆盖率（秋/江/夜/泊… 等主题语素在诗中的出现比例）；
 *   3) 题目原字与题目二字组的直接字面命中。
 * 输出 0-100 分与命中证据，供排序解释。
 */

declare(strict_types=1);

namespace Lishi;

class Relevance
{
    private static ?array $topics = null;

    public static function topics(): array
    {
        return self::$topics ??= lishi_json(LISHI_DATA . '/topics.json')['topics'];
    }

    /**
     * 把会员输入的题目匹配到本地主题词库。
     * @return array{key:string,name:string,topic:array,query:string}|null
     */
    public static function matchTopic(string $input): ?array
    {
        $input = trim($input);
        if ($input === '') {
            return null;
        }
        $han = implode('', lishi_han_chars($input));
        $best = null;
        $bestScore = 0;
        foreach (self::topics() as $key => $t) {
            $score = 0;
            foreach (($t['aliases'] ?? []) as $alias) {
                $ah = implode('', lishi_han_chars($alias));
                if ($han === $ah || $input === $alias) {
                    $score = max($score, 100);
                } elseif ($ah !== '' && (mb_strpos($han, $ah) !== false || mb_strpos($ah, $han) !== false)) {
                    $score = max($score, 70 - abs(mb_strlen($ah) - mb_strlen($han)) * 5);
                }
            }
            if (mb_strpos($han, $t['name']) !== false || mb_strpos($t['name'], $han) !== false) {
                $score = max($score, 60);
            }
            // 题目字与主题字重合
            $overlap = 0;
            foreach (array_unique(lishi_han_chars($han)) as $ch) {
                if (in_array($ch, $t['chars'] ?? [], true)) {
                    $overlap++;
                }
            }
            $score = max($score, min(40, $overlap * 10));
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = ['key' => $key, 'name' => $t['name'], 'topic' => $t, 'query' => $input, 'matchScore' => $score];
            }
        }
        return $best;
    }

    /**
     * 计算诗与题目的相关度。
     * @param array|null $match matchTopic() 的返回；null 时仅按题目原字做字面重叠
     * @return array{score:int, matchedWords:array, matchedChars:array, evidence:array}
     */
    public static function scorePoem(string $poemText, ?array $match): array
    {
        $poemHan = implode('', lishi_han_chars($poemText));
        $evidence = [];

        // 3) 题目原字直接命中（无论是否命中主题库）
        $query = $match['query'] ?? '';
        $queryChars = array_values(array_unique(lishi_han_chars($query)));
        $qFound = [];
        foreach ($queryChars as $ch) {
            if (mb_strpos($poemHan, $ch) !== false) {
                $qFound[] = $ch;
            }
        }
        $qScore = $queryChars ? (count($qFound) / count($queryChars)) * 12 : 0;

        // 题目二字组直接命中
        $bigramScore = 0;
        $qHan = implode('', $queryChars);
        for ($i = 0; $i + 1 < mb_strlen($qHan); $i++) {
            $bg = mb_substr($qHan, $i, 2);
            if (mb_strpos($poemHan, $bg) !== false) {
                $bigramScore += 6;
                $evidence[] = "题面词「{$bg}」入诗";
            }
        }
        $bigramScore = min(12, $bigramScore);

        if (!$match) {
            $score = (int)round($qScore + $bigramScore + count($qFound) * 2);
            return ['score' => max(0, min(100, $score)), 'matchedWords' => [], 'matchedChars' => $qFound,
                'evidence' => $evidence + ['未匹配本地主题库，按题面字面重合计算']];
        }

        $topic = $match['topic'];

        // 1) 扩展词命中
        $wordScore = 0;
        $matchedWords = [];
        foreach (($topic['words'] ?? []) as $w) {
            $c = mb_substr_count($poemHan, $w);
            if ($c > 0) {
                $matchedWords[] = ['word' => $w, 'count' => $c];
                $wordScore += min($c, 2) * 5;
            }
        }
        $wordScore = min(46, $wordScore);
        if ($matchedWords) {
            $names = array_slice(array_map(fn($x) => $x['word'], $matchedWords), 0, 10);
            $evidence[] = '主题词命中：' . implode('、', $names);
        }

        // 2) 主题字覆盖
        $chars = $topic['chars'] ?? [];
        $foundChars = [];
        foreach ($chars as $ch) {
            if (mb_strpos($poemHan, $ch) !== false) {
                $foundChars[] = $ch;
            }
        }
        $charScore = $chars ? (count($foundChars) / count($chars)) * 34 : 0;
        if ($foundChars) {
            $evidence[] = '主题语素覆盖：' . implode('', array_slice($foundChars, 0, 14));
        }

        $score = (int)round($wordScore + $charScore + $qScore + $bigramScore);
        return [
            'score' => max(0, min(100, $score)),
            'matchedWords' => $matchedWords,
            'matchedChars' => $foundChars,
            'evidence' => $evidence,
            'topicName' => $match['name'] ?? null,
        ];
    }
}
