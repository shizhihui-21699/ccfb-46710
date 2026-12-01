<?php
/**
 * MeterPatterns — 五/七言近体诗的标准句型、关键位与起式序列推断。
 *
 * 五言四型：
 *   A 仄仄平平仄 (ZZPPZ, 仄起仄收)   B 平平仄仄平 (PPZZP, 平起平收)
 *   C 平平平仄仄 (PPPZZ, 平起仄收)   D 仄仄仄平平 (ZZZPP, 仄起平收)
 * 七言四型为五言各加两字前缀：
 *   A 平平仄仄平平仄 (PPZZPPZ)       B 仄仄平平仄仄平 (ZZPPZZP)
 *   C 仄仄平平平仄仄 (ZZPPPZZ)       D 平平仄仄仄平平 (PPZZZPP)
 *
 * 序列按首句第二字（关键位）平仄与首句末字是否平收（首句入韵）推断，
 * 与王力《诗词格律》的粘对规则一致。
 */

declare(strict_types=1);

namespace Lishi;

class MeterPatterns
{
    /** @return array<string,string> 句型 => 平仄串（P 平 Z 仄） */
    public static function patterns(int $len): array
    {
        return $len === 7 ? [
            'A' => 'PPZZPPZ', // 平平仄仄平平仄
            'B' => 'ZZPPZZP', // 仄仄平平仄仄平
            'C' => 'ZZPPPZZ', // 仄仄平平平仄仄
            'D' => 'PPZZZPP', // 平平仄仄仄平平
        ] : [
            'A' => 'ZZPPZ',   // 仄仄平平仄
            'B' => 'PPZZP',   // 平平仄仄平
            'C' => 'PPPZZ',   // 平平平仄仄
            'D' => 'ZZZPP',   // 仄仄仄平平
        ];
    }

    /** 关键位（1 基）：五言 2、4；七言 2、4、6。返回 0 基下标。 */
    public static function keyIndexes(int $len): array
    {
        return $len === 7 ? [1, 3, 5] : [1, 3];
    }

    /**
     * 根据首句推断全篇句型序列（长度 = 句数，超出 8 句循环）。
     *
     * @return array{seq:array<int,string>, l1Type:string, firstRhyme:bool, startTone:string}
     */
    public static function inferSequence(Poem $poem): array
    {
        $len = $poem->charLen ?: 5;
        $pats = self::patterns($len);
        $l1 = $poem->lines[0] ?? null;
        $vec = $l1 ? $l1->toneVector() : '';
        $endTone = $vec !== '' ? substr($vec, -1) : 'Z';
        $pos2 = strlen($vec) >= 2 ? $vec[1] : 'Z'; // 0 基下标 1 = 第二字

        $firstRhyme = $endTone === 'P';
        if (!$firstRhyme) {
            // 首句仄收：不入韵
            if ($len === 5) {
                $seq = $pos2 === 'P'
                    ? ['C', 'D', 'A', 'B', 'C', 'D', 'A', 'B'] // 平起仄收
                    : ['A', 'B', 'C', 'D', 'A', 'B', 'C', 'D']; // 仄起仄收
                $l1Type = $pos2 === 'P' ? 'C' : 'A';
            } else {
                $seq = $pos2 === 'P'
                    ? ['A', 'B', 'C', 'D', 'A', 'B', 'C', 'D'] // 平起仄收（甲起）
                    : ['C', 'D', 'A', 'B', 'C', 'D', 'A', 'B']; // 仄起仄收（丙起）
                $l1Type = $pos2 === 'P' ? 'A' : 'C';
            }
        } else {
            // 首句平收：入韵
            if ($len === 5) {
                $seq = $pos2 === 'Z'
                    ? ['D', 'B', 'C', 'D', 'A', 'B', 'C', 'D'] // 仄起入韵（丁起）
                    : ['B', 'D', 'A', 'B', 'C', 'D', 'A', 'B']; // 平起入韵（乙起）
                $l1Type = $pos2 === 'Z' ? 'D' : 'B';
            } else {
                $seq = $pos2 === 'Z'
                    ? ['B', 'D', 'A', 'B', 'C', 'D', 'A', 'B'] // 仄起入韵（乙起）
                    : ['D', 'B', 'C', 'D', 'A', 'B', 'C', 'D']; // 平起入韵（丁起）
                $l1Type = $pos2 === 'Z' ? 'B' : 'D';
            }
        }

        $n = $poem->lineCount ?: count($poem->lines);
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $out[] = $seq[$i % 8];
        }
        return ['seq' => $out, 'l1Type' => $l1Type, 'firstRhyme' => $firstRhyme, 'startTone' => $pos2];
    }

    /** 押韵句下标：序列中句型末字为平（B/D）的句子。 */
    public static function rhymeLineIndexes(array $seq, int $len): array
    {
        $pats = self::patterns($len);
        $idx = [];
        foreach ($seq as $i => $type) {
            if (substr($pats[$type], -1) === 'P') {
                $idx[] = $i;
            }
        }
        return $idx;
    }

    /**
     * 按首句句型直接给出标准序列（生成器使用）。
     * @return array<int,string>
     */
    public static function sequenceForStart(int $len, string $l1Type, int $lineCount = 8): array
    {
        $table5 = [
            'C' => ['C', 'D', 'A', 'B', 'C', 'D', 'A', 'B'], // 平起仄收
            'A' => ['A', 'B', 'C', 'D', 'A', 'B', 'C', 'D'], // 仄起仄收
            'D' => ['D', 'B', 'C', 'D', 'A', 'B', 'C', 'D'], // 仄起入韵
            'B' => ['B', 'D', 'A', 'B', 'C', 'D', 'A', 'B'], // 平起入韵
        ];
        $table7 = [
            'A' => ['A', 'B', 'C', 'D', 'A', 'B', 'C', 'D'], // 平起仄收
            'C' => ['C', 'D', 'A', 'B', 'C', 'D', 'A', 'B'], // 仄起仄收
            'B' => ['B', 'D', 'A', 'B', 'C', 'D', 'A', 'B'], // 仄起入韵
            'D' => ['D', 'B', 'C', 'D', 'A', 'B', 'C', 'D'], // 平起入韵
        ];
        $table = $len === 7 ? $table7 : $table5;
        $base = $table[$l1Type] ?? $table[$len === 7 ? 'D' : 'B'];
        $out = [];
        for ($i = 0; $i < $lineCount; $i++) {
            $out[] = $base[$i % 8];
        }
        return $out;
    }

    public static function patternText(string $type, int $len): string
    {
        return self::patterns($len)[$type] ?? '?';
    }
}
