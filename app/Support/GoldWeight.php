<?php

namespace App\Support;

/**
 * Bangladeshi gold weights, in one place: 1 ভরি = 16 আনা, 1 আনা = 6 রতি, 1 রতি = 10 পয়েন্ট, so 1 ভরি = 960 পয়েন্ট = 11.664 gram.
 * A weight is stored as whole POINTS (the smallest unit a jeweller's scale is read in), so adding and pricing never drifts.
 * resources/js/support/goldWeight.js is the same arithmetic for the screens — change both together.
 */
class GoldWeight
{
    public const POINTS_PER_RATI = 10;

    public const POINTS_PER_ANNA = 60;

    public const POINTS_PER_VORI = 960;

    public const GRAMS_PER_VORI = 11.664;

    /** metal => the grades a shop quotes a day rate for. 'sonaton' is the traditional (unhallmarked) grade. */
    public const GRADES = ['gold' => ['22', '21', '18', 'sonaton'], 'silver' => ['22', '21', '18', 'sonaton']];

    public static function toPoints(float $vori = 0, float $anna = 0, float $rati = 0, float $point = 0): int
    {
        return (int) round($vori * self::POINTS_PER_VORI + $anna * self::POINTS_PER_ANNA + $rati * self::POINTS_PER_RATI + $point);
    }

    /** @return array{vori:int,anna:int,rati:int,point:int} */
    public static function split(int $points): array
    {
        $points = max(0, $points);

        return [
            'vori' => intdiv($points, self::POINTS_PER_VORI),
            'anna' => intdiv($points % self::POINTS_PER_VORI, self::POINTS_PER_ANNA),
            'rati' => intdiv($points % self::POINTS_PER_ANNA, self::POINTS_PER_RATI),
            'point' => $points % self::POINTS_PER_RATI,
        ];
    }

    /** "1 ভরি 2 আনা 3 রতি" — zero parts left out */
    public static function label(int $points): string
    {
        $names = ['vori' => 'ভরি', 'anna' => 'আনা', 'rati' => 'রতি', 'point' => 'পয়েন্ট'];
        $parts = [];
        foreach (self::split($points) as $key => $n) {
            if ($n > 0) {
                $parts[] = $n.' '.$names[$key];
            }
        }

        return $parts ? implode(' ', $parts) : '0 আনা';
    }

    public static function gradeLabel(string $metal, string $grade): string
    {
        $g = $grade === 'sonaton' ? 'সনাতন' : $grade.'K';

        return $metal === 'silver' ? 'রুপা '.$g : $g;
    }

    /** selling price of one piece: weight x the day's rate per vori, plus making and stone charges, to the whole taka */
    public static function price(int $points, float $ratePerVori, float $making = 0, float $stone = 0): float
    {
        return round($points / self::POINTS_PER_VORI * $ratePerVori + $making + $stone);
    }
}
