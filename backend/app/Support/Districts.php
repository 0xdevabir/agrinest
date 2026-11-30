<?php

namespace App\Support;

use Illuminate\Support\Str;

/** The canonical district list (config/districts.php) and the matching of free text to it. */
class Districts
{
    /** @return list<string> canonical English names */
    public static function names(): array
    {
        return array_column(config('districts.districts'), 'en');
    }

    /** Maps English, Bangla and alias spellings to the canonical name; null when nothing matches. */
    public static function normalize(?string $value): ?string
    {
        $key = self::key($value);
        if ($key === '') {
            return null;
        }

        return self::lookup()[$key] ?? null;
    }

    /** Divisions with their districts, for the select box. */
    public static function grouped(): array
    {
        $districts = collect(config('districts.districts'));

        return collect(config('districts.divisions'))->map(fn ($d, $id) => [
            'id' => $id,
            'en' => $d['en'],
            'bn' => $d['bn'],
            'districts' => $districts->where('division', $id)->map(fn ($x) => ['en' => $x['en'], 'bn' => $x['bn']])->values()->all(),
        ])->values()->all();
    }

    private static function lookup(): array
    {
        static $map = null;
        if ($map === null) {
            $map = [];
            foreach (config('districts.districts') as $d) {
                foreach ([$d['en'], $d['bn'], ...($d['aliases'] ?? [])] as $name) {
                    $map[self::key($name)] = $d['en'];
                }
            }
        }

        return $map;
    }

    private static function key(?string $value): string
    {
        $value = Str::lower(trim((string) $value));
        // "Cox's Bazar", "coxs bazar", "Mymensingh District" and "ময়মনসিংহ জেলা" all mean the same place.
        $value = preg_replace('/\s+(district|zila|zilla|জেলা)$/u', '', $value);

        return preg_replace('/[\s\'’.\-]+/u', '', $value);
    }
}
