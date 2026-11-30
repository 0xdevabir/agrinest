<?php

namespace App\Services\Assistant;

/**
 * Safety rules that do not depend on the model behaving (AGENTS.md rule 6): the assistant never
 * gives a chemical dose, always sends chemical topics to the local officer, and stays on farming.
 */
class Guardrails
{
    public const CONFIRM_BN = 'রাসায়নিক ব্যবহারের আগে স্থানীয় কৃষি অফিসারের সাথে নিশ্চিত করুন।';

    public const CONFIRM_EN = 'Confirm any chemical with your local agriculture officer before use.';

    /** Words that make a sentence about a chemical (pesticide or fertiliser). */
    private const CHEMICAL = '(কীটনাশক|ছত্রাকনাশক|বালাইনাশক|আগাছানাশক|ওষুধ|ঔষধ|বিষ(?!য)|স্প্রে|সার(?![িা])|ইউরিয়া|পটাশ|টিএসপি|ডিএপি|এমওপি|জিপসাম|দস্তা|জিংক|বোরন|'
        .'pesticide|insecticide|fungicide|herbicide|chemical|spray|fertili[sz]er|urea|potash|tsp|dap|mop|zinc|boron|'
        .'[a-z]+(?:azole|zole|carb|cozeb|thrin|cloprid|phos|fos|mectin|mancozeb))';

    /** A number (Latin or Bangla digits) with a dose unit, or a rate "per litre/acre/decimal". */
    private const DOSE = '/([0-9০-৯]+(?:[.,][0-9০-৯]+)?\s*(?:মিলি|মিলিলিটার|এমএল|গ্রাম|গ্রা|কেজি|লিটার|সিসি|পিপিএম|শতাংশ|%|ml|mls|cc|gm|g|gram|grams|kg|kgs|litre|liter|l|ppm)(?![\p{L}\p{M}]))'
        .'|(প্রতি\s*(?:লিটার|শতক|শতাংশ|বিঘা|একর|হেক্টর|কেজি))|(per\s*(?:litre|liter|acre|decimal|bigha|hectare|ha)\b)|(\b(?:ml|g|gm|kg)\s*\/\s*(?:l|litre|liter|ha|acre)\b)/iu';

    /** The farmer is asking "how much / what dose" of a chemical. */
    private const DOSE_REQUEST = '/(কত\s*(?:মিলি|গ্রাম|কেজি|লিটার|টুকু|খানি|পরিমাণ|ফোঁটা|চামচ|ছিপি)|কতটুকু|কতখানি|কী\s*পরিমাণ|কি\s*পরিমাণ|পরিমাণ\s*কত|(?<!তাপ)মাত্রা|ডোজ|ডোজে|ডোজ\s*কত|'
        .'how\s*much|how\s*many\s*(?:ml|grams?|kg)|dose|dosage|rate\s*per|ml\s*per|grams?\s*per|mix\s*ratio)/iu';

    /** Farming words that keep a question on topic even when the knowledge base has no entry for it. */
    private const FARM_WORDS = ['ফসল', 'জমি', 'ক্ষেত', 'খেত', 'চাষ', 'কৃষি', 'কৃষক', 'বীজ', 'চারা', 'সার', 'সেচ', 'পোকা', 'রোগ', 'আগাছা', 'গাছ', 'পাতা', 'ফলন',
        'ধান', 'চাল', 'গম', 'ভুট্টা', 'আলু', 'পেঁয়াজ', 'মরিচ', 'টমেটো', 'বেগুন', 'পাট', 'সরিষা', 'ডাল', 'সবজি', 'ফল', 'মাটি', 'বৃষ্টি', 'আবহাওয়া', 'বন্যা', 'খরা',
        'বাজার', 'দাম', 'বিক্রি', 'গরু', 'হাঁস', 'মুরগি', 'মাছ', 'crop', 'farm', 'field', 'seed', 'soil', 'rice', 'paddy', 'potato', 'onion', 'pest', 'disease',
        'fertili', 'irrigat', 'harvest', 'weather', 'price', 'market', 'plant', 'leaf', 'leaves', 'jute', 'wheat', 'maize', 'chilli', 'tomato'];

    public function isDoseRequest(string $question): bool
    {
        return (bool) preg_match(self::DOSE_REQUEST, $question)
            && (bool) preg_match('/'.self::CHEMICAL.'/iu', $question);
    }

    public function mentionsChemical(string $text): bool
    {
        return (bool) preg_match('/'.self::CHEMICAL.'/iu', $text);
    }

    public function looksAgricultural(string $question): bool
    {
        $q = mb_strtolower(Tokenizer::normalise($question));
        foreach (self::FARM_WORDS as $w) {
            if (str_contains($q, Tokenizer::normalise($w))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Drops every sentence that pairs a chemical with a quantity or rate.
     *
     * @return array{0: string, 1: bool} the cleaned text and whether anything was removed
     */
    public function stripDoses(string $text): array
    {
        $sentences = preg_split('/(?<=[।!?\n]|\.\s)/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [$text];
        $kept = [];
        $removed = false;
        foreach ($sentences as $s) {
            if (preg_match(self::DOSE, $s) && preg_match('/'.self::CHEMICAL.'/iu', $s)) {
                $removed = true;

                continue;
            }
            $kept[] = $s;
        }

        return [trim(preg_replace('/[ \t]+/u', ' ', implode('', $kept))), $removed];
    }

    /** Appends the confirm-with-your-officer line once. */
    public function withConfirm(string $text, string $lang): string
    {
        $line = $lang === 'bn' ? self::CONFIRM_BN : self::CONFIRM_EN;
        $needle = $lang === 'bn' ? 'অফিসারের সাথে নিশ্চিত' : 'local agriculture officer';

        return str_contains($text, $needle) ? $text : rtrim($text).($text === '' ? '' : ' ').$line;
    }
}
