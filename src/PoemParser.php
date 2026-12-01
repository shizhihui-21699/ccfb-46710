<?php
/**
 * PoemParser — 把会员贴入的文本切分为诗句，并逐字解析。
 * 按标点/空白切分后只保留长度为 5 或 7 的纯汉字段（自动忽略标题、作者等短段）。
 */

declare(strict_types=1);

namespace Lishi;

class PoemLine
{
    public string $text;
    /** @var ResolvedChar[] */
    public array $marks = [];
    public int $length;

    public function __construct(string $text)
    {
        $this->text = $text;
        $this->length = mb_strlen($text);
    }

    public function toneVector(): string
    {
        return implode('', array_map(fn(ResolvedChar $m) => $m->tone, $this->marks));
    }

    public function lastMark(): ?ResolvedChar
    {
        return $this->marks[$this->length - 1] ?? null;
    }
}

class Poem
{
    public string $raw;
    /** @var PoemLine[] */
    public array $lines = [];
    public int $charLen = 0;   // 每句字数 5|7
    public int $lineCount = 0;
    public string $formLabel = ''; // 五律/七律/五绝/七绝/五言N句…

    public function __construct(string $raw)
    {
        $this->raw = $raw;
    }
}

class PoemParser
{
    public function __construct(private ToneResolver $resolver = new ToneResolver())
    {
    }

    public function parse(string $raw, ?string $rhymeYunForPass2 = null): Poem
    {
        $poem = new Poem($raw);
        // 按所有标点与空白切分（含中英文标点、换行）
        $segments = preg_split('/[\s\x{3000}，。！？；：、,.!?;:\(\)（）《》「」『』"\'…—\-·]+/u', $raw) ?: [];
        foreach ($segments as $seg) {
            $han = lishi_han_chars($seg);
            $len = count($han);
            if ($len !== 5 && $len !== 7) {
                continue; // 标题、作者、夹注等
            }
            $line = new PoemLine(implode('', $han));
            foreach ($han as $ch) {
                $line->marks[] = $this->resolver->resolve($ch, $line->text);
            }
            $poem->lines[] = $line;
        }

        $poem->lineCount = count($poem->lines);
        if ($poem->lineCount > 0) {
            $poem->charLen = $poem->lines[0]->length;
            $kind = $poem->charLen === 7 ? '七' : '五';
            if ($poem->lineCount === 8) {
                $poem->formLabel = $kind . '律';
            } elseif ($poem->lineCount === 4) {
                $poem->formLabel = $kind . '绝';
            } else {
                $poem->formLabel = $kind . '言' . $poem->lineCount . '句';
            }
        }
        return $poem;
    }

    /**
     * 韵部确定后，对韵脚字做第二次解析（韵脚从韵）。
     * @param int[] $rhymeLineIndexes 韵脚所在行下标
     */
    public function reresolveRhymePositions(Poem $poem, string $targetYun, array $rhymeLineIndexes): void
    {
        foreach ($rhymeLineIndexes as $i) {
            if (!isset($poem->lines[$i])) {
                continue;
            }
            $line = $poem->lines[$i];
            $idx = $line->length - 1;
            $ch = $line->text[$idx] ?? null;
            // mb 安全取字
            $chars = preg_split('//u', $line->text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $ch = $chars[$idx] ?? $ch;
            if ($ch === null) {
                continue;
            }
            $line->marks[$idx] = $this->resolver->resolve($ch, $line->text, $targetYun, true);
        }
    }
}
