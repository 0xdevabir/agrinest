<?php

namespace App\Services\Assistant;

/**
 * Bangla-aware tokens for retrieval. Bangla vowel signs and the hasanta are combining marks, so
 * words are split on anything that is not a letter, mark or digit. Common case endings are stripped
 * (ধানের → ধান, পাতায় → পাতা) only when a real stem of three or more code points remains.
 */
class Tokenizer
{
    /** Longest first, so "গুলোর" is removed before "র". */
    private const BN_SUFFIXES = ['গুলোর', 'গুলো', 'গুলি', 'দেরকে', 'দের', 'য়ের', 'য়ে', 'েরা', 'ের', 'টির', 'টা', 'টি', 'কে', 'তে', 'রা', 'য়', 'র', 'ে'];

    private const STOP = [
        // Bangla function words and question words
        'আমার', 'আমি', 'আমরা', 'আমাদের', 'তুমি', 'আপনি', 'আপনার', 'সে', 'তার', 'এই', 'ওই', 'সেই', 'এটা', 'এটি', 'ওটা', 'কী', 'কি', 'কেন', 'কোন', 'কোনো',
        'কিভাবে', 'কীভাবে', 'কবে', 'কখন', 'কোথায়', 'কত', 'কতটা', 'করব', 'করবো', 'করি', 'করুন', 'করে', 'করা', 'করতে', 'হয়', 'হয়ে', 'হচ্ছে', 'হলে', 'হবে',
        'হল', 'হলো', 'যাচ্ছে', 'গেছে', 'আছে', 'নেই', 'না', 'ও', 'এবং', 'আর', 'বা', 'কিন্তু', 'তবে', 'যদি', 'তাহলে', 'জন্য', 'থেকে', 'দিয়ে', 'সাথে', 'মধ্যে',
        'উপর', 'নিচে', 'খুব', 'বেশি', 'কম', 'একটি', 'একটা', 'এক', 'দিন', 'দেব', 'দেবো', 'দিব', 'দেওয়া', 'দিন', 'নিন', 'পারে', 'পারি', 'উচিত', 'এখন', 'সব',
        'যে', 'যা', 'তা', 'তো', 'ই', 'ভাই', 'দয়া', 'বলুন', 'বলেন', 'জানতে', 'চাই', 'লাগবে', 'লাগে', 'হতে', 'কিছু', 'অনেক', 'নয়', 'এ', 'সময়',
        // English
        'the', 'a', 'an', 'is', 'are', 'my', 'i', 'me', 'we', 'you', 'what', 'why', 'how', 'when', 'which', 'do', 'does', 'should', 'can', 'to', 'of', 'in',
        'on', 'for', 'and', 'or', 'it', 'its', 'with', 'from', 'be', 'this', 'that', 'there', 'please', 'tell', 'about', 'getting', 'get', 'turning',
    ];

    /** @return list<string> */
    public static function tokens(string $text): array
    {
        $text = mb_strtolower(self::normalise($text));
        $words = preg_split('/[^\p{L}\p{M}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $out = [];
        static $stop = null;
        $stop ??= array_flip(array_map(fn ($s) => self::normalise($s), self::STOP));
        foreach ($words as $w) {
            if (isset($stop[$w]) || mb_strlen($w) < 2) {
                continue;
            }
            $w = self::stem($w);
            if (! isset($stop[$w]) && mb_strlen($w) >= 2) {
                $out[] = $w;
            }
        }

        return $out;
    }

    /** Unify the two ways Bangla য়/ড়/ঢ় can be typed (precomposed or with a nukta) and drop ZWJ/ZWNJ. */
    public static function normalise(string $text): string
    {
        $text = str_replace(["\u{09AF}\u{09BC}", "\u{09A1}\u{09BC}", "\u{09A2}\u{09BC}", "\u{200C}", "\u{200D}"], ["\u{09DF}", "\u{09DC}", "\u{09DD}", '', ''], $text);

        return class_exists(\Normalizer::class) ? (\Normalizer::normalize($text, \Normalizer::FORM_C) ?: $text) : $text;
    }

    private static function stem(string $w): string
    {
        if (preg_match('/^[a-z]+$/', $w)) {
            return strlen($w) > 4 ? preg_replace('/(ing|es|s)$/', '', $w) : $w;
        }
        foreach (self::BN_SUFFIXES as $suffix) {
            $suffix = self::normalise($suffix);
            if (str_ends_with($w, $suffix) && mb_strlen($w) - mb_strlen($suffix) >= 3) {
                return mb_substr($w, 0, mb_strlen($w) - mb_strlen($suffix));
            }
        }

        return $w;
    }
}
