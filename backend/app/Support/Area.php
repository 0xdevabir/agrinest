<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Upazila and union names come from farmers, agents and map lookups, so they are free text.
 * Officers are matched to land by these names, so every value is stored in one normal form:
 * trimmed, single-spaced, without "Upazila"/"Union" suffixes, English in Title Case.
 * "  mithapukur upazila " and "Mithapukur" are the same upazila.
 */
class Area
{
    public static function upazila(?string $value): ?string
    {
        return self::clean($value, '(upazila|upozila|thana|উপজেলা|থানা)');
    }

    public static function union(?string $value): ?string
    {
        return self::clean($value, '(union|union parishad|ইউনিয়ন|ইউনিয়ন পরিষদ|ইউপি)');
    }

    private static function clean(?string $value, string $suffix): ?string
    {
        $value = trim((string) preg_replace('/\s+/u', ' ', (string) $value));
        $value = trim((string) preg_replace('/\s+'.$suffix.'$/iu', '', $value));
        if ($value === '') {
            return null;
        }

        // Latin text gets Title Case; Bangla has no case and is kept as written.
        return preg_match('/^[\x20-\x7E]+$/', $value) ? Str::title(Str::lower($value)) : $value;
    }
}
