<?php

declare(strict_types=1);

namespace Ldb\Stats;

/**
 * Equal-width histogram buckets (pure). Integer columns with a small range get one bucket per
 * value; integer widths are whole numbers so bucket edges stay integers.
 */
final class Histogram
{
    public const BUCKETS = 10;

    /** @return array{lo:float,hi:float,width:float,count:int} */
    public static function plan(float $lo, float $hi, bool $integer, int $buckets = self::BUCKETS): array
    {
        $buckets = max(1, $buckets);
        if ($hi < $lo) {
            [$lo, $hi] = [$hi, $lo];
        }
        if ($hi == $lo) {
            return ['lo' => $lo, 'hi' => $hi, 'width' => 1.0, 'count' => 1];
        }
        if ($integer) {
            $lo = floor($lo);
            $span = floor($hi) - $lo + 1;
            if ($span <= $buckets) {
                return ['lo' => $lo, 'hi' => floor($hi), 'width' => 1.0, 'count' => (int) $span];
            }
            $width = ceil($span / $buckets);
            return ['lo' => $lo, 'hi' => floor($hi), 'width' => $width, 'count' => (int) ceil($span / $width)];
        }
        return ['lo' => $lo, 'hi' => $hi, 'width' => ($hi - $lo) / $buckets, 'count' => $buckets];
    }

    /**
     * Bucket list from GROUP BY rows; indexes outside 0..count-1 (the maximum lands on `count`,
     * float rounding) are clamped into the edge buckets.
     * @param array{lo:float,hi?:float,width:float,count:int} $plan
     * @param array<int,array{ldb_b:mixed,ldb_n:mixed}> $rows
     * @return array<int,array{from:float,to:float,count:int}>
     */
    public static function buckets(array $plan, array $rows, bool $integer): array
    {
        $count = max(1, (int) $plan['count']);
        $counts = array_fill(0, $count, 0);
        foreach ($rows as $r) {
            if (($r['ldb_b'] ?? null) === null) {
                continue;
            }
            $i = (int) floor((float) $r['ldb_b']);
            $i = max(0, min($count - 1, $i));
            $counts[$i] += (int) $r['ldb_n'];
        }
        $out = [];
        foreach ($counts as $i => $n) {
            $from = $plan['lo'] + $i * $plan['width'];
            $to = $integer ? $from + $plan['width'] - 1 : $from + $plan['width'];
            if ($count === 1 && !$integer) {
                $to = $from;
            }
            if (isset($plan['hi']) && $i === $count - 1) {
                $to = min($to, (float) $plan['hi']); // last bucket ends at the maximum
            }
            $out[] = ['from' => $from, 'to' => $to, 'count' => $n];
        }
        return $out;
    }
}
