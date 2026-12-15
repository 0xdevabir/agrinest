<?php

use App\Services\Prices\DamMarketReportSource;
use App\Services\Prices\DamTickerSource;

// Planning values for estimates. Yields (t/ha) and reference prices (BDT/kg) are approximate
// national figures; rice, potato and tomato come from the earlier BBS seed, the rest should be
// checked against current BBS/DAM data before they are quoted as official.
$stages = fn (array $names) => array_map(fn ($s) => ['id' => $s[0], 'en' => $s[1], 'bn' => $s[2], 'until' => $s[3]], $names);

$grain = $stages([
    ['seedling', 'Seedling', 'চারা', 0.16],
    ['vegetative', 'Growing', 'কুশি ও বৃদ্ধি', 0.42],
    ['flowering', 'Flowering', 'থোড় ও ফুল', 0.70],
    ['ripening', 'Ripening', 'দানা পাকা', 1.0],
]);
$root = $stages([
    ['sprout', 'Sprouting', 'অঙ্কুরোদগম', 0.18],
    ['vegetative', 'Leaf growth', 'পাতার বৃদ্ধি', 0.50],
    ['bulking', 'Bulking', 'কন্দ বৃদ্ধি', 0.85],
    ['ripening', 'Ready soon', 'তোলার সময়', 1.0],
]);
$fruit = $stages([
    ['seedling', 'Seedling', 'চারা', 0.20],
    ['vegetative', 'Growing', 'গাছের বৃদ্ধি', 0.45],
    ['flowering', 'Flowering', 'ফুল', 0.65],
    ['ripening', 'Fruiting', 'ফল ধরা', 1.0],
]);

return [
    'chemical_note' => [
        'en' => 'Confirm any chemical with your local agriculture officer before use (BRRI/DAE guidance).',
        'bn' => 'রাসায়নিক ব্যবহারের আগে স্থানীয় কৃষি কর্মকর্তার সাথে নিশ্চিত করুন (BRRI/DAE নির্দেশনা)।',
    ],

    'crops' => [
        'rice' => ['en' => 'Rice', 'bn' => 'ধান', 'emoji' => '🌾', 'family' => 'cereal', 'days' => 130, 't_per_ha' => 3.2, 'price' => 30, 'water' => 'high', 'sow_months' => [1, 2, 6, 7, 8, 12], 'stages' => $grain, 'fertilize_at' => ['vegetative', 'flowering']],
        'wheat' => ['en' => 'Wheat', 'bn' => 'গম', 'emoji' => '🌿', 'family' => 'cereal', 'days' => 110, 't_per_ha' => 3.2, 'price' => 38, 'water' => 'medium', 'sow_months' => [11, 12], 'stages' => $grain, 'fertilize_at' => ['vegetative']],
        'maize' => ['en' => 'Maize', 'bn' => 'ভুট্টা', 'emoji' => '🌽', 'family' => 'cereal', 'days' => 120, 't_per_ha' => 7.0, 'price' => 28, 'water' => 'medium', 'sow_months' => [10, 11, 12, 2, 3], 'stages' => $grain, 'fertilize_at' => ['vegetative', 'flowering']],
        'potato' => ['en' => 'Potato', 'bn' => 'আলু', 'emoji' => '🥔', 'family' => 'solanaceae', 'days' => 90, 't_per_ha' => 20.0, 'price' => 25, 'water' => 'medium', 'sow_months' => [10, 11, 12], 'stages' => $root, 'fertilize_at' => ['vegetative']],
        'tomato' => ['en' => 'Tomato', 'bn' => 'টমেটো', 'emoji' => '🍅', 'family' => 'solanaceae', 'days' => 100, 't_per_ha' => 15.0, 'price' => 40, 'water' => 'medium', 'sow_months' => [9, 10, 11], 'stages' => $fruit, 'fertilize_at' => ['vegetative', 'flowering']],
        'brinjal' => ['en' => 'Brinjal', 'bn' => 'বেগুন', 'emoji' => '🍆', 'family' => 'solanaceae', 'days' => 130, 't_per_ha' => 14.0, 'price' => 40, 'water' => 'medium', 'sow_months' => [6, 7, 8, 9, 10], 'stages' => $fruit, 'fertilize_at' => ['vegetative', 'flowering']],
        'onion' => ['en' => 'Onion', 'bn' => 'পেঁয়াজ', 'emoji' => '🧅', 'family' => 'allium', 'days' => 110, 't_per_ha' => 10.0, 'price' => 60, 'water' => 'medium', 'sow_months' => [10, 11, 12], 'stages' => $root, 'fertilize_at' => ['vegetative']],
        'mustard' => ['en' => 'Mustard', 'bn' => 'সরিষা', 'emoji' => '🌼', 'family' => 'brassica', 'days' => 85, 't_per_ha' => 1.4, 'price' => 80, 'water' => 'low', 'sow_months' => [10, 11], 'stages' => $grain, 'fertilize_at' => ['vegetative']],
        'lentil' => ['en' => 'Lentil', 'bn' => 'মসুর', 'emoji' => '🫘', 'family' => 'legume', 'days' => 105, 't_per_ha' => 1.1, 'price' => 110, 'water' => 'low', 'sow_months' => [10, 11], 'stages' => $grain, 'fertilize_at' => []],
        'jute' => ['en' => 'Jute', 'bn' => 'পাট', 'emoji' => '🌱', 'family' => 'fiber', 'days' => 120, 't_per_ha' => 2.2, 'price' => 65, 'water' => 'medium', 'sow_months' => [3, 4, 5], 'stages' => $grain, 'fertilize_at' => ['vegetative']],
    ],

    'diseases' => [
        'rice_blast' => ['en' => 'Rice blast', 'bn' => 'ধানের ব্লাস্ট রোগ', 'severity' => 'high',
            'steps_en' => ['Remove and burn affected leaves', 'Keep water controlled and avoid long waterlogging', 'Use an approved fungicide only on local advice'],
            'steps_bn' => ['আক্রান্ত পাতা ও গাছ সরিয়ে পুড়িয়ে ফেলুন', 'ক্ষেতে পানি নিয়ন্ত্রণ রাখুন, অতিরিক্ত জলাবদ্ধতা এড়ান', 'প্রয়োজনে অনুমোদিত ছত্রাকনাশক স্থানীয় পরামর্শ অনুযায়ী ব্যবহার করুন']],
        'brown_spot' => ['en' => 'Brown spot', 'bn' => 'বাদামি দাগ রোগ', 'severity' => 'medium',
            'steps_en' => ['Use balanced fertilizer with potash', 'Use disease-free seed next season', 'Spray an approved fungicide only on local advice'],
            'steps_bn' => ['সুষম সার ও পটাশ ব্যবহার করুন', 'পরের মৌসুমে রোগমুক্ত বীজ ব্যবহার করুন', 'প্রয়োজনে অনুমোদিত ছত্রাকনাশক পরামর্শ অনুযায়ী স্প্রে করুন']],
        'leaf_yellowing' => ['en' => 'Leaf yellowing', 'bn' => 'পাতা হলুদ হওয়া', 'severity' => 'medium',
            'steps_en' => ['Check for nutrient shortage or standing water', 'Do not add extra nitrogen until an officer confirms', 'Take a closer photo of both leaf sides'],
            'steps_bn' => ['পুষ্টির ঘাটতি বা জমে থাকা পানি পরীক্ষা করুন', 'কর্মকর্তা নিশ্চিত না করা পর্যন্ত বাড়তি নাইট্রোজেন দেবেন না', 'পাতার দুই পাশের কাছ থেকে ছবি তুলুন']],
        'healthy' => ['en' => 'Looks healthy', 'bn' => 'ফসল সুস্থ মনে হচ্ছে', 'severity' => 'none',
            'steps_en' => ['Keep checking regularly', 'Follow today\'s water and fertilizer advice'],
            'steps_bn' => ['নিয়মিত পর্যবেক্ষণ চালিয়ে যান', 'আজকের সেচ ও সার পরামর্শ মেনে চলুন']],
        // Classes of the Crop Guard model (ml/taxonomy.json). Advice follows BRRI/DAE practice and never gives doses.
        'leaf_scald' => ['en' => 'Leaf scald', 'bn' => 'পাতা ঝলসানো (লিফ স্ক্যাল্ড) রোগ', 'severity' => 'medium',
            'steps_en' => ['Do not add extra nitrogen fertilizer for now', 'Keep the drains clear and use balanced fertilizer with potash', 'Use an approved fungicide only on your officer\'s advice'],
            'steps_bn' => ['এখন বাড়তি ইউরিয়া সার দেবেন না', 'নালা পরিষ্কার রাখুন, পটাশসহ সুষম সার দিন', 'ছত্রাকনাশক শুধু কর্মকর্তার পরামর্শে ব্যবহার করুন']],
        'tungro' => ['en' => 'Rice tungro', 'bn' => 'ধানের টুংরো রোগ', 'severity' => 'high',
            'steps_en' => ['Pull out and bury yellow, stunted plants', 'Check for green leafhoppers and use a light trap', 'Tell your officer now: tungro spreads to nearby fields'],
            'steps_bn' => ['হলুদ ও খাটো হয়ে যাওয়া গাছ তুলে মাটিতে পুঁতে ফেলুন', 'সবুজ পাতাফড়িং আছে কিনা দেখুন, আলোক ফাঁদ ব্যবহার করুন', 'এখনই কর্মকর্তাকে জানান: টুংরো আশপাশের জমিতে ছড়ায়']],
        'rice_stripe' => ['en' => 'Rice stripe virus', 'bn' => 'ধানের স্ট্রাইপ ভাইরাস রোগ', 'severity' => 'medium',
            'steps_en' => ['Remove plants with striped, twisted leaves', 'Keep the field and bunds free of weeds where planthoppers hide', 'Ask your officer before any spray'],
            'steps_bn' => ['ডোরাকাটা ও মোচড়ানো পাতার গাছ তুলে ফেলুন', 'জমি ও আইল আগাছামুক্ত রাখুন, সেখানে গাছফড়িং লুকিয়ে থাকে', 'কোনো স্প্রের আগে কর্মকর্তাকে জিজ্ঞেস করুন']],
        'leaffolder' => ['en' => 'Rice leaffolder damage', 'bn' => 'পাতা মোড়ানো পোকার আক্রমণ', 'severity' => 'medium',
            'steps_en' => ['Put bamboo perches in the field for birds', 'Use a light trap at night to check the moths', 'Spray only if your officer confirms the damage is high'],
            'steps_bn' => ['পাখি বসার জন্য জমিতে ডাল বা কঞ্চি পুঁতে দিন (পার্চিং)', 'রাতে আলোক ফাঁদ দিয়ে মথের সংখ্যা দেখুন', 'ক্ষতি বেশি বলে কর্মকর্তা নিশ্চিত করলেই কেবল স্প্রে করুন']],
        'insect_damage' => ['en' => 'Insect damage', 'bn' => 'পোকার আক্রমণ', 'severity' => 'medium',
            'steps_en' => ['Send a close photo of the insect itself', 'Use perches for birds and a light trap', 'Ask your officer before any insecticide'],
            'steps_bn' => ['পোকাটির কাছ থেকে একটি ছবি পাঠান', 'পাখি বসার ডাল ও আলোক ফাঁদ ব্যবহার করুন', 'কীটনাশকের আগে কর্মকর্তাকে জিজ্ঞেস করুন']],
        'unknown' => ['en' => 'Not sure yet', 'bn' => 'নিশ্চিত শনাক্ত করা যায়নি', 'severity' => 'low',
            'steps_en' => ['Take another clear photo in daylight', 'Wait for the officer\'s review before using chemicals'],
            'steps_bn' => ['দিনের আলোয় আরেকটি পরিষ্কার ছবি তুলুন', 'রাসায়নিক ব্যবহারের আগে কর্মকর্তার পর্যালোচনার অপেক্ষা করুন']],
    ],

    // ---- WS4: live market prices (DAM) --------------------------------------------------------
    'prices' => [
        // Sources agrinest:prices:fetch runs, in order. Each is a class implementing
        // App\Services\Prices\PriceSource; register new ones in 'source_classes'.
        //   dam_ticker        – market.dam.gov.bd home-page ticker: Dhaka retail ranges (fast, works)
        //   dam_market_report – per-market daily report form (slow; DAM currently returns empty tables)
        'sources' => array_filter(explode(',', (string) env('PRICES_SOURCES', 'dam_ticker,dam_market_report'))),
        'source_classes' => [
            'dam_ticker' => DamTickerSource::class,
            'dam_market_report' => DamMarketReportSource::class,
        ],
        // Sources whose rows count as "live" (anything else, e.g. seed_demo or a CSV import, is shown as cached).
        'live_sources' => ['dam_ticker', 'dam_market_report'],
        'dam' => [
            'url' => env('DAM_MARKET_URL', 'https://market.dam.gov.bd'),
            // dam.gov.bd serves an incomplete TLS chain. Verification is turned off ONLY for the
            // hosts listed here; every other client keeps full verification.
            'insecure_hosts' => array_filter(explode(',', (string) env('DAM_INSECURE_TLS_HOSTS', 'market.dam.gov.bd,dam.gov.bd'))),
            'timeout' => (int) env('DAM_TIMEOUT', 90), // the report page takes ~35 s to render
            'retries' => (int) env('DAM_RETRIES', 2),
            'time_budget_s' => (int) env('DAM_TIME_BUDGET', 900),
            // Markets polled every night: [division "id|name", district "id|name", upazila "id|name", market "id|name", our district].
            // IDs come from the form's <option> values on market.dam.gov.bd/market_daily_price_report.
            'markets' => [
                ['1|ঢাকা', '1|ঢাকা', '178|ঢাকা সদর ', '263|কারওয়ান বাজার', 'Dhaka'],
                ['1|ঢাকা', '4|ময়মনসিংহ', '185|ময়মনসিংহ সদর', '275|মেছুয়া বাজার', 'Mymensingh'],
                ['1|ঢাকা', '4|ময়মনসিংহ', '185|ময়মনসিংহ সদর', '274|ময়মনসিংহ সদর', 'Mymensingh'],
            ],
            'price_types' => ['5' => 'wholesale', '4' => 'retail'],
        ],
        // Bangla/English commodity names (as DAM and AgriPriceBD write them) → our crop ids.
        'aliases' => [
            'rice' => ['চাল', 'চাউল', 'মোটা চাল', 'সরু চাল', 'মাঝারি চাল', 'ধান', 'rice', 'paddy', 'coarse rice'],
            'wheat' => ['গম', 'wheat'],
            'maize' => ['ভুট্টা', 'maize', 'corn'],
            'potato' => ['আলু', 'potato'],
            'tomato' => ['টমেটো', 'tomato'],
            'brinjal' => ['বেগুন', 'brinjal', 'eggplant'],
            'onion' => ['পেঁয়াজ', 'পিঁয়াজ', 'পেয়াজ', 'onion'],
            'chilli' => ['কাঁচা মরিচ', 'মরিচ', 'শুকনা মরিচ', 'chilli', 'green chilli', 'chili'],
            'mustard' => ['সরিষা', 'mustard'],
            'lentil' => ['মসুর', 'মসুর ডাল', 'lentil'],
            'jute' => ['পাট', 'jute'],
        ],
        // Names containing these are a different commodity ("মিষ্টি আলু" is sweet potato, not potato).
        'exclude' => ['মিষ্টি আলু', 'sweet potato', 'মুগ', 'ছোলা', 'খেসারি', 'রসুন', 'garlic', 'আদা'],
        // Unit → kg, so every price can be compared per kg.
        'units' => ['kg' => 1, 'কেজি' => 1, 'quintal' => 100, 'কুইন্টাল' => 100, 'maund' => 37.3242, 'মণ' => 37.3242, 'mon' => 37.3242, 'ton' => 1000, 'টন' => 1000],
        'stale_after_hours' => (int) env('PRICES_STALE_HOURS', 72),
        // Replace config('agri.crops.*.price') with the latest DAM wholesale price when there is one.
        'override_reference' => (bool) env('PRICES_OVERRIDE_REFERENCE', true),
        // Hint rule: sell when today is clearly above the 30-day mean, wait when clearly below and rising.
        'hint' => ['band_pct' => 5, 'min_points' => 5],
        'disclaimer' => [
            'bn' => 'এটি শুধু তথ্য, পরামর্শ নয়। দাম বাজার ও মানভেদে আলাদা হতে পারে। উৎস: কৃষি বিপণন অধিদপ্তর (DAM)।',
            'en' => 'Information only, not financial advice. Prices vary by market and quality. Source: Department of Agricultural Marketing (DAM).',
        ],
    ],

    // ---- WS4: listings may not exceed what YieldMax expects the land to produce ----------------
    'listing_cap' => [
        'enabled' => (bool) env('LISTING_CAP_ENABLED', true),
        'tolerance' => (float) env('LISTING_CAP_TOLERANCE', 0.2), // on top of the high estimate
    ],

    // ---- WS4: NASA POWER climate baselines feed YieldMax only when switched on ---------------------
    'yield' => [
        'use_nasa_power' => (bool) env('YIELD_USE_NASA_POWER', false),
    ],

    // ---- WS4: consent (Bangladesh PDPO 2025) ---------------------------------------------------
    'consent' => [
        'purposes' => ['sms', 'location', 'photo_training'],
        'version' => env('CONSENT_VERSION', '2026-11'),
    ],
];
