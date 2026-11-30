<?php

namespace App\Support;

/** Small Bangla text helpers for server-rendered messages (SMS, explanations). */
class Bangla
{
    private const DIGITS = ['0' => '০', '1' => '১', '2' => '২', '3' => '৩', '4' => '৪', '5' => '৫', '6' => '৬', '7' => '৭', '8' => '৮', '9' => '৯'];

    /** 12.5 → "১২.৫" */
    public static function digits(int|float|string $value): string
    {
        return strtr((string) $value, self::DIGITS);
    }

    /** The district's Bangla name from config/districts.php, or the input when unknown. */
    public static function district(?string $en): ?string
    {
        if ($en === null) {
            return null;
        }
        static $map = null;
        $map ??= array_column(config('districts.districts', []), 'bn', 'en');

        return $map[$en] ?? $en;
    }
}
