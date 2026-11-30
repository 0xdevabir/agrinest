<?php

namespace App\Services\Passport;

/** Bangla digits for server-written labels. */
final class Bn
{
    public static function digits(int|float|string $v): string
    {
        return strtr((string) $v, ['0' => '০', '1' => '১', '2' => '২', '3' => '৩', '4' => '৪', '5' => '৫', '6' => '৬', '7' => '৭', '8' => '৮', '9' => '৯']);
    }
}
