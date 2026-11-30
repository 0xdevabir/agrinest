<?php

namespace App\Support;

/** Bangladeshi mobile numbers, stored in the local 11-digit form 01XXXXXXXXX. */
class Phone
{
    public const PATTERN = '/^01[3-9]\d{8}$/';

    /** Strips spaces and dashes and turns +880 / 880 / 00880 prefixes into the local 0. */
    public static function normalize(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }
        // Bangla digits typed on a Bangla keyboard are still a phone number.
        $value = strtr($value, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']);
        $value = preg_replace('/[\s\-().]/', '', $value);

        return preg_replace('/^(\+|00)?880(?=1)/', '0', $value);
    }

    public static function rule(): string
    {
        return 'regex:'.self::PATTERN;
    }
}
