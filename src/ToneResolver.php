<?php
/**
 * ToneResolver — 逐字判定古音平仄。
 *
 * 判音优先级（拿不准按常见做法）：
 *   1. data/polyphone.json 中按词义搭配命中的规则（多音字按词义）；
 *   2. 韵脚位置且给定目标韵部时，取该韵部读音（韵脚从韵）；
 *   3. 规则库 default（常见做法）；
 *   4. 韵书唯一读音；
 *   5. 韵书首读（低置信度，保留全部异读）；
 *   6. 韵书未收字：用本地现代拼音按今调暂判（1/2 为平，3/4 为仄），并标记。
 *
 * 入声字（cat=ru）一律判仄，即使现代拼音是阴平/阳平（dú、zhuó、guó、bié…）。
 */

declare(strict_types=1);

namespace Lishi;

class ResolvedChar
{
    public string $ch;
    /** P=平 Z=仄 ?=未知 */
    public string $tone = '?';
    /** ping|shang|qu|ru|modern */
    public string $cat = '';
    public string $yun = '';
    public string $note = '';
    /** rule|rhyme|default|dict|first|modern|unknown */
    public string $confidence = 'unknown';
    public string $label = '';
    public ?string $modernPy = null;
    public ?int $modernTone = null;
    public bool $modernFlatRusheng = false;
    /** @var array<int,array{cat:string,yun:string,note:string}> */
    public array $alternatives = [];

    public function isZe(): bool
    {
        return $this->tone === 'Z';
    }

    public function isRu(): bool
    {
        return $this->cat === 'ru';
    }

    public function toArray(): array
    {
        return [
            'ch' => $this->ch,
            'tone' => $this->tone,
            'cat' => $this->cat,
            'yun' => $this->yun,
            'yunLabel' => $this->yun !== '' ? Yunshu::yunFull($this->yun) : null,
            'note' => $this->note,
            'confidence' => $this->confidence,
            'label' => $this->label,
            'modern' => $this->modernPy !== null ? ['py' => $this->modernPy, 'tone' => $this->modernTone] : null,
            'modernFlatRusheng' => $this->modernFlatRusheng,
            'alternatives' => $this->alternatives,
        ];
    }
}

class ToneResolver
{
    /**
     * @param string $ch 单个汉字
     * @param string $lineContext 所在整句（用于词义搭配匹配）
     * @param string|null $rhymeYun 目标韵部 id（韵脚二次解析时传入）
     * @param bool $rhymePos 是否韵脚位
     */
    public function resolve(string $ch, string $lineContext = '', ?string $rhymeYun = null, bool $rhymePos = false): ResolvedChar
    {
        $mark = new ResolvedChar();
        $mark->ch = $ch;
        $modern = Yunshu::modernReading($ch);
        if ($modern) {
            $mark->modernPy = $modern['py'];
            $mark->modernTone = $modern['tone'];
        }

        $readings = Yunshu::readings($ch);
        foreach ($readings as $r) {
            $mark->alternatives[] = $r;
        }

        // 1) 多音字词义规则
        $rule = Yunshu::polyphoneRules()[$ch] ?? null;
        if (is_array($rule)) {
            foreach (($rule['senses'] ?? []) as $sense) {
                if ($this->senseMatches($sense, $lineContext)) {
                    $this->applyReading($mark, $sense['cat'], $sense['yun'] ?? '', $sense['label'] ?? $sense['cat'], 'rule');
                    $this->finishModernFlag($mark);
                    return $mark;
                }
            }
        }

        // 2) 韵脚从韵
        if ($rhymePos && $rhymeYun !== null) {
            foreach ($readings as $r) {
                if ($r['yun'] === $rhymeYun) {
                    $this->applyReading($mark, $r['cat'], $r['yun'], $r['note'] ?: '韵脚从韵', 'rhyme');
                    $this->finishModernFlag($mark);
                    return $mark;
                }
            }
        }

        // 3) 规则 default
        if (is_array($rule) && isset($rule['default']) && is_array($rule['default'])) {
            $d = $rule['default'];
            $this->applyReading($mark, $d[0], $d[1] ?? '', $d[2] ?? '常见读法', 'default');
            $this->finishModernFlag($mark);
            return $mark;
        }

        // 4) 韵书唯一读音
        if (count($readings) === 1) {
            $r = $readings[0];
            $this->applyReading($mark, $r['cat'], $r['yun'], $r['note'] ?: '平水韵唯一读音', 'dict');
            $this->finishModernFlag($mark);
            return $mark;
        }

        // 5) 多音且无规则：取首读，低置信
        if (count($readings) > 1) {
            $r = $readings[0];
            $this->applyReading($mark, $r['cat'], $r['yun'], $r['note'] ?: '多音多义，按韵书首读暂判', 'first');
            $mark->label = '多音多义，未命中词义规则，按韵书首读暂判（建议人工复核）';
            $this->finishModernFlag($mark);
            return $mark;
        }

        // 6) 韵书未收：现代拼音今调暂判
        if ($modern) {
            $tone = in_array($modern['tone'], [1, 2], true) ? 'P' : 'Z';
            $mark->tone = $tone;
            $mark->cat = 'modern';
            $mark->confidence = 'modern';
            $mark->label = '平水韵未收字，按现代拼音声调暂判';
            return $mark;
        }

        $mark->tone = '?';
        $mark->confidence = 'unknown';
        $mark->label = '韵书与拼音库均未收录，平仄未知';
        return $mark;
    }

    private function senseMatches(array $sense, string $context): bool
    {
        foreach (($sense['when'] ?? []) as $pat) {
            if ($pat !== '' && mb_strpos($context, $pat) !== false) {
                return true;
            }
        }
        if (!empty($sense['regex'])) {
            foreach ((array)$sense['regex'] as $re) {
                if (@preg_match($re, $context) === 1) {
                    return true;
                }
            }
        }
        return false;
    }

    private function applyReading(ResolvedChar $mark, string $cat, string $yun, string $label, string $confidence): void
    {
        $mark->cat = $cat;
        $mark->yun = $yun;
        $mark->note = $label;
        $mark->label = $label;
        $mark->confidence = $confidence;
        $mark->tone = $cat === 'ping' ? 'P' : 'Z'; // shang/qu/ru 皆仄
    }

    private function finishModernFlag(ResolvedChar $mark): void
    {
        // 核心难点：入声字即使今天读阴平/阳平，格律仍按古音判仄（tone 已在 applyReading 置 Z）。
        $mark->modernFlatRusheng = $mark->cat === 'ru'
            && $mark->modernTone !== null
            && in_array($mark->modernTone, [1, 2], true);
    }
}
