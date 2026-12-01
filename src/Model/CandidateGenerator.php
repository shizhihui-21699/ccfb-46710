<?php
/**
 * CandidateGenerator — 本地“模拟模型”的候选诗生成器。
 *
 * 不调用任何外部模型：按近体诗标准谱把二字词库填入槽位，
 * 槽位关键位（二、四、六字）的平仄由 ToneResolver 用同一套平水韵数据计算，
 * 韵脚取自目标韵部字库。提供多种生成策略，产出质量/特征不同的多首候选，
 * 再由 Pipeline 统一检查、打分、排序（模拟真实模型多候选 + 服务端校验）。
 */

declare(strict_types=1);

namespace Lishi\Model;

use Lishi\MeterPatterns;
use Lishi\ToneResolver;
use Lishi\Yunshu;

class CandidateGenerator
{
    private array $bank;
    private ToneResolver $resolver;
    /** @var array<int,array{w:string,tags:array,tones:string}> */
    private array $words = [];
    /** @var array<string,array<int,array{w:string,tags:array,tones:string}>> 按完整二字调型 PP/PZ/ZP/ZZ */
    private array $byPair = [];
    /** @var array<string,array<int,array{w:string,tags:array,tones:string}>> 按第二字调 */
    private array $bySecond = ['P' => [], 'Z' => []];
    /** @var array<string,string[]> */
    private array $rhymePicks = [];
    /** @var string[] */
    private array $zeTails = [];
    /** @var array<string,true> 全诗已用词（避免跨句重复同一词） */
    private array $usedWords = [];
    /** @var array<string,true> 已用韵脚字 */
    private array $usedRhymeChars = [];

    public function __construct(?ToneResolver $resolver = null)
    {
        $this->resolver = $resolver ?? new ToneResolver();
        $this->bank = lishi_json(LISHI_DATA . '/wordbank.json');
        $seen = [];
        foreach ($this->bank['words'] as $entry) {
            $w = $entry['w'];
            if (isset($seen[$w])) {
                continue;
            }
            $seen[$w] = true;
            $marks = [];
            foreach (preg_split('//u', $w, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $ch) {
                $marks[] = $this->resolver->resolve($ch, $w);
            }
            $tones = implode('', array_map(fn($m) => $m->tone, $marks));
            if (str_contains($tones, '?') || strlen($tones) !== 2) {
                continue;
            }
            $rec = ['w' => $w, 'tags' => $entry['tags'] ?? [], 'tones' => $tones];
            $this->words[] = $rec;
            $this->byPair[$tones][] = $rec;
            $this->bySecond[$tones[1]][] = $rec;
        }
        $this->rhymePicks = $this->bank['rhymePicks'] ?? [];
        foreach (($this->bank['zeTails'] ?? []) as $ch) {
            $m = $this->resolver->resolve($ch, $ch);
            if ($m->tone === 'Z') {
                $this->zeTails[] = $ch;
            }
        }
    }

    /**
     * 生成候选。
     * @param array|null $topicMatch Relevance::matchTopic() 返回
     * @return array<int,array{strategy:string,label:string,poem:string,seed:int}>
     */
    public function generate(string $yunId, int $len, int $lineCount, int $count, ?array $topicMatch): array
    {
        $topicTags = $topicMatch['topic']['tags'] ?? [];
        $topicChars = $topicMatch['topic']['chars'] ?? [];

        $strategies = [
            ['key' => 'strict_ping', 'label' => '严整·平起首句入韵', 'start' => $len === 7 ? 'D' : 'B', 'mode' => 'strict', 'linyun' => false, 'rescue' => false],
            ['key' => 'strict_ze', 'label' => '严整·仄起首句入韵', 'start' => $len === 7 ? 'B' : 'D', 'mode' => 'strict', 'linyun' => false, 'rescue' => false],
            ['key' => 'linyun_first', 'label' => '首句邻韵·孤雁出群', 'start' => $len === 7 ? 'D' : 'B', 'mode' => 'strict', 'linyun' => true, 'rescue' => false],
            ['key' => 'guping_rescue', 'label' => '孤平拗救变体', 'start' => $len === 7 ? 'B' : 'D', 'mode' => 'strict', 'linyun' => false, 'rescue' => true],
            ['key' => 'rough', 'label' => '写意草稿·待格律校正', 'start' => $len === 7 ? 'D' : 'B', 'mode' => 'key', 'linyun' => false, 'rescue' => false],
        ];

        $out = [];
        for ($c = 0; $c < $count; $c++) {
            $st = $strategies[$c % count($strategies)];
            $seed = 20261202 + $c * 7919;
            mt_srand($seed);
            $this->usedWords = [];
            $this->usedRhymeChars = [];

            $seq = MeterPatterns::sequenceForStart($len, $st['start'], $lineCount);
            $pats = MeterPatterns::patterns($len);
            $lines = [];
            $rescueDone = false;
            $neighborYun = null;
            if ($st['linyun']) {
                $linIds = Yunshu::linYunIds($yunId);
                $neighborYun = $linIds[0] ?? null;
            }

            foreach ($seq as $i => $type) {
                $expected = $pats[$type];
                $isRhymeLine = substr($expected, -1) === 'P';
                $rescueLine = $st['rescue'] && $type === 'B' && !$rescueDone;
                if ($rescueLine) {
                    $rescueDone = true;
                }
                $lineUsed = [];
                $line = $this->assembleLine($len, $expected, $st['mode'], $topicTags, $topicChars, $lineUsed, $seed + $i * 131, [
                    'rhymeYun' => $isRhymeLine ? ($st['linyun'] && $i === 0 && $neighborYun ? $neighborYun : $yunId) : null,
                    'zeTail' => !$isRhymeLine,
                    'rescueLine' => $rescueLine,
                    'linyunPick' => $st['linyun'] && $i === 0,
                ]);
                if ($line === null) {
                    $line = str_repeat('口', $len);
                }
                $lines[] = $line;
            }
            $out[] = [
                'strategy' => $st['key'],
                'label' => $st['label'],
                'poem' => implode("\n", $lines),
                'seed' => $seed,
            ];
        }
        return $out;
    }

    private function assembleLine(int $len, string $expected, string $mode, array $topicTags, array $topicChars, array &$lineUsed, int $seed, array $opt): ?string
    {
        mt_srand($seed);
        $chars = [];
        $pairCount = $len === 7 ? 3 : 2;

        // 拗救句每个槽位的目标调型（构造被引擎识别的救句）
        $rescueWants = null;
        if (!empty($opt['rescueLine'])) {
            if ($len === 7 && strlen($expected) === 7 && $expected === 'ZZPPZZP') {
                $rescueWants = ['ZZ', 'ZP', 'PZ']; // 仄仄仄平平仄平
            } elseif ($len === 5 && $expected === 'PPZZP') {
                $rescueWants = ['ZP', 'PZ'];       // 仄平平仄平
            }
        }

        for ($slot = 0; $slot < $pairCount; $slot++) {
            $expPair = substr($expected, $slot * 2, 2);
            $wantPair = $rescueWants[$slot] ?? null;
            $word = $this->pickWord($expPair, $mode, $topicTags, $topicChars, $lineUsed, $seed + $slot * 17, $wantPair);
            if ($word === null) {
                return null;
            }
            $wcs = preg_split('//u', $word['w'], -1, PREG_SPLIT_NO_EMPTY) ?: [];
            foreach ($wcs as $ch) {
                $chars[] = $ch;
                $lineUsed[$ch] = true;
            }
            $this->usedWords[$word['w']] = true;
        }

        // 末字
        if (!empty($opt['rhymeYun'])) {
            $tail = $this->pickRhymeChar($opt['rhymeYun'], $topicChars, $lineUsed, $seed + 999, !empty($opt['linyunPick']));
            if ($tail === null) {
                return null;
            }
            $chars[] = $tail;
            $lineUsed[$tail] = true;
            $this->usedRhymeChars[$tail] = true;
        } elseif (!empty($opt['zeTail'])) {
            $tail = $this->pickZeTail($topicChars, $lineUsed, $seed + 999);
            if ($tail === null) {
                return null;
            }
            $chars[] = $tail;
            $lineUsed[$tail] = true;
        }
        return implode('', $chars);
    }

    /**
     * 选词。
     * @param string|null $wantPair 显式要求的完整二字调型（拗救构造用）
     */
    private function pickWord(string $expPair, string $mode, array $topicTags, array $topicChars, array $lineUsed, int $seed, ?string $wantPair = null): ?array
    {
        mt_srand($seed);
        if ($wantPair !== null) {
            $candidates = $this->byPair[$wantPair] ?? [];
        } elseif ($mode === 'strict') {
            $candidates = $this->byPair[$expPair] ?? [];
        } else {
            $candidates = $this->bySecond[$expPair[1]] ?? [];
        }

        $filtered = [];
        foreach ($candidates as $rec) {
            if (isset($this->usedWords[$rec['w']])) {
                continue;
            }
            $cs = preg_split('//u', $rec['w'], -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $repeat = false;
            foreach ($cs as $c) {
                if (isset($lineUsed[$c])) {
                    $repeat = true;
                    break;
                }
            }
            if (!$repeat) {
                $filtered[] = $rec;
            }
        }
        if (!$filtered) {
            // 极端约束下放宽句内字限制，但仍避免跨诗重复词
            foreach ($candidates as $rec) {
                if (!isset($this->usedWords[$rec['w']])) {
                    $filtered[] = $rec;
                }
            }
        }
        if (!$filtered) {
            return null;
        }

        // 主题亲和 + 确定性抖动
        $scored = [];
        foreach ($filtered as $rec) {
            $aff = 0;
            foreach ($rec['tags'] as $tag) {
                if (in_array($tag, $topicTags, true)) {
                    $aff += 3;
                }
            }
            foreach (preg_split('//u', $rec['w'], -1, PREG_SPLIT_NO_EMPTY) ?: [] as $c) {
                if (in_array($c, $topicChars, true)) {
                    $aff += 2;
                }
            }
            $scored[] = ['rec' => $rec, 'score' => $aff * 10 + mt_rand(0, 25)];
        }
        usort($scored, fn($a, $b) => $b['score'] <=> $a['score']);
        $top = array_slice($scored, 0, min(3, count($scored)));
        return $top[mt_rand(0, count($top) - 1)]['rec'];
    }

    private function pickRhymeChar(string $yunId, array $topicChars, array $lineUsed, int $seed, bool $preferTopic): ?string
    {
        mt_srand($seed);
        $all = lishi_json(LISHI_DATA . '/yun_chars.json');
        $official = $all[$yunId] ?? [];
        $curated = $this->rhymePicks[$yunId] ?? [];

        // 优先：手写常用韵字（且确属该韵），避免抽到韵书里的生僻字/部首字
        $curatedValid = [];
        foreach ($curated as $ch) {
            if (!in_array($ch, $official, true)) {
                continue;
            }
            $m = $this->resolver->resolve($ch, $ch, $yunId, true);
            if ($m->tone === 'P' && !isset($lineUsed[$ch]) && !isset($this->usedRhymeChars[$ch])) {
                $curatedValid[] = $ch;
            }
        }
        if ($curatedValid) {
            return $this->chooseThemed($curatedValid, $topicChars, $preferTopic);
        }

        // 兜底：官方韵字表
        $valid = [];
        foreach ($official as $ch) {
            $m = $this->resolver->resolve($ch, $ch, $yunId, true);
            if ($m->tone === 'P' && !isset($lineUsed[$ch]) && !isset($this->usedRhymeChars[$ch])) {
                $valid[] = $ch;
            }
        }
        if (!$valid) {
            foreach ($official as $ch) {
                $m = $this->resolver->resolve($ch, $ch, $yunId, true);
                if ($m->tone === 'P' && !isset($this->usedRhymeChars[$ch])) {
                    $valid[] = $ch;
                }
            }
        }
        if (!$valid) {
            return null;
        }
        return $this->chooseThemed($valid, $topicChars, $preferTopic);
    }

    private function chooseThemed(array $pool, array $topicChars, bool $preferTopic): string
    {
        if ($preferTopic) {
            $themed = array_values(array_filter($pool, fn($c) => in_array($c, $topicChars, true)));
            if ($themed) {
                return $themed[mt_rand(0, count($themed) - 1)];
            }
        }
        return $pool[mt_rand(0, count($pool) - 1)];
    }

    private function pickZeTail(array $topicChars, array $lineUsed, int $seed): ?string
    {
        mt_srand($seed);
        $valid = array_values(array_filter($this->zeTails, fn($c) => !isset($lineUsed[$c])));
        if (!$valid) {
            $valid = $this->zeTails;
        }
        if (!$valid) {
            return null;
        }
        $themed = array_values(array_filter($valid, fn($c) => in_array($c, $topicChars, true)));
        if ($themed && mt_rand(0, 100) < 60) {
            return $themed[mt_rand(0, count($themed) - 1)];
        }
        return $valid[mt_rand(0, count($valid) - 1)];
    }
}
