<?php
/**
 * Yunshu — 平水韵数据层：106 韵元数据、单字古音读音、现代拼音、邻韵聚类。
 * 数据由 scripts/build_data.py 从 vendor/upstream 的开源韵书数据转换而来，全部本地。
 */

declare(strict_types=1);

namespace Lishi;

class Yunshu
{
    private static ?array $yunbu = null;
    private static ?array $chars = null;
    private static ?array $modern = null;
    private static ?array $poly = null;
    private static ?array $yunById = null;

    public static function yunbu(): array
    {
        return self::$yunbu ??= lishi_json(LISHI_DATA . '/yunbu.json');
    }

    /** @return array<string, array<int, array{0:string,1:string,2:string}>> 字 => [cat,yunId,note] */
    public static function chars(): array
    {
        return self::$chars ??= lishi_json(LISHI_DATA . '/chars.json');
    }

    /** @return array<string, array{0:string,1:int}> 字 => [现代带调拼音, 声调1-4/0] */
    public static function modern(): array
    {
        return self::$modern ??= lishi_json(LISHI_DATA . '/modern.json');
    }

    public static function polyphoneRules(): array
    {
        if (self::$poly === null) {
            $j = lishi_json(LISHI_DATA . '/polyphone.json');
            self::$poly = $j['chars'] ?? [];
        }
        return self::$poly;
    }

    public static function yuns(): array
    {
        return self::yunbu()['yuns'];
    }

    public static function yunById(string $id): ?array
    {
        if (self::$yunById === null) {
            self::$yunById = [];
            foreach (self::yuns() as $y) {
                self::$yunById[$y['id']] = $y;
            }
        }
        return self::$yunById[$id] ?? null;
    }

    /**
     * 解析会员输入的韵部：支持 "XP7"、"下平七阳"、"七阳"、"阳"、"二冬"、"上平一东"。
     * 平水韵押韵只取平声 30 部；若输入指向仄声韵，返回该韵但调用方应提示。
     */
    public static function resolveYunInput(string $input): ?array
    {
        $input = trim($input);
        if ($input === '') {
            return null;
        }
        // 直接 id
        $byId = self::yunById(strtoupper($input));
        if ($byId !== null) {
            return $byId;
        }
        $norm = str_replace([' ', '　', '平水韵', '韵', '部'], '', $input);
        $candidates = [];
        foreach (self::yuns() as $y) {
            if ($norm === $y['id'] || $norm === $y['full'] || $norm === $y['label'] || $norm === $y['name']) {
                $candidates[] = $y;
            }
            // 宽松：输入含韵目名即可
            if (mb_strlen($norm) >= 1 && mb_strpos($norm, $y['name']) !== false && mb_strlen($y['name']) === 1) {
                $candidates[] = $y;
            }
        }
        if (!$candidates) {
            return null;
        }
        // 同名时优先平声韵（律诗押韵场景），其次上平/下平
        usort($candidates, function (array $a, array $b): int {
            $rank = fn(array $y): int => $y['cat'] === 'ping' ? 0 : ($y['cat'] === 'ru' ? 3 : 2);
            return $rank($a) <=> $rank($b);
        });
        return $candidates[0];
    }

    /** 单字在韵书中的全部古音读音 [['cat'=>..,'yun'=>..,'note'=>..], ...] */
    public static function readings(string $ch): array
    {
        $raw = self::chars()[$ch] ?? [];
        $out = [];
        foreach ($raw as $r) {
            $out[] = ['cat' => $r[0], 'yun' => $r[1], 'note' => $r[2] ?? ''];
        }
        return $out;
    }

    public static function modernReading(string $ch): ?array
    {
        $m = self::modern()[$ch] ?? null;
        if (!$m) {
            return null;
        }
        return ['py' => $m[0], 'tone' => (int)$m[1]];
    }

    public static function clusterId(string $yunId): string
    {
        return self::yunById($yunId)['cluster'] ?? '';
    }

    public static function clusterName(string $clusterId): string
    {
        foreach (self::yunbu()['clusters'] as $c) {
            if ($c['id'] === $clusterId) {
                return $c['name'];
            }
        }
        return $clusterId;
    }

    /** 同一邻韵聚类中的其他韵部 id。 */
    public static function linYunIds(string $yunId): array
    {
        $cid = self::clusterId($yunId);
        if ($cid === '') {
            return [];
        }
        foreach (self::yunbu()['clusters'] as $c) {
            if ($c['id'] === $cid) {
                return array_values(array_filter($c['yuns'], fn($id) => $id !== $yunId));
            }
        }
        return [];
    }

    /** 两韵是否为邻韵（音近聚类且不同部）。 */
    public static function isLinYun(string $a, string $b): bool
    {
        if ($a === $b || $a === '' || $b === '') {
            return false;
        }
        $ca = self::clusterId($a);
        return $ca !== '' && $ca === self::clusterId($b);
    }

    public static function yunFull(string $yunId): string
    {
        return self::yunById($yunId)['full'] ?? $yunId;
    }
}
