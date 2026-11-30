<?php

/*
 * Krishi Passport: a farmer-owned, consented, verifiable farm record.
 *
 * The Farm Reliability Score is a transparent weighted sum of rule-based components.
 * It is NOT a credit decision. It never reads name, gender, age, religion, phone,
 * farm size or location (district only picks the local yield baseline to compare against).
 */
return [
    'version' => 'passport-v1',

    // Weights add up to 100. Change them here; the UI and API show whatever is set.
    'weights' => [
        'completeness' => (int) env('PASSPORT_W_COMPLETENESS', 15),
        'history' => (int) env('PASSPORT_W_HISTORY', 20),
        'yield_consistency' => (int) env('PASSPORT_W_YIELD', 20),
        'disease_response' => (int) env('PASSPORT_W_RESPONSE', 15),
        'officer_verified' => (int) env('PASSPORT_W_VERIFIED', 15),
        'market_reliability' => (int) env('PASSPORT_W_MARKET', 15),
    ],

    // A component with no data at all scores this (neutral), so a new farmer is not punished
    // for what has not happened yet, and is not rewarded either.
    'neutral_score' => 50,

    // Harvested seasons that earn the full "seasons of history" score.
    'full_history_seasons' => 4,

    // Scan → guidance done: at or under `fast_days` scores full, at or over `slow_days` scores zero.
    'response' => ['fast_days' => 3, 'slow_days' => 21],

    // District baseline needs this many other farmers' harvests of the crop; otherwise the national planning yield is used.
    'baseline_min_samples' => 3,

    'share' => [
        'purposes' => ['loan', 'insurance', 'buyer'],
        'scopes' => ['summary', 'summary_map'],
        'days' => [7, 30],
        // Active shares a farmer may hold at once.
        'max_active' => (int) env('PASSPORT_MAX_ACTIVE_SHARES', 10),
        'token_length' => 48,
    ],

    // Each share is recorded in the consents table as passport_<purpose>.
    'consent_prefix' => 'passport_',

    'disclaimer' => [
        'bn' => 'এটি ঋণ বা বিমার সিদ্ধান্ত নয়। এটি কৃষকের সম্মতিতে শেয়ার করা যাচাইযোগ্য খামার রেকর্ড। স্কোর শুধু নিয়মভিত্তিক সারাংশ; চূড়ান্ত সিদ্ধান্ত প্রতিষ্ঠানের নিজস্ব যাচাইয়ের উপর নির্ভর করে।',
        'en' => 'This is NOT a credit or insurance decision. It is a verifiable farm record shared with the farmer\'s consent. The score is a rule-based summary only; any decision rests on the institution\'s own assessment.',
    ],

    'not_used' => ['name', 'gender', 'age', 'religion', 'ethnicity', 'phone', 'village', 'farm_size', 'exact_location'],
];
