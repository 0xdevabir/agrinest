<?php

// Disaster Shield (দুর্যোগ সুরক্ষা): event types, damage types, loss pricing and weather suggestions.
return [
    'types' => [
        'flood' => ['en' => 'Flood', 'bn' => 'বন্যা'],
        'flash_flood' => ['en' => 'Flash flood', 'bn' => 'আকস্মিক বন্যা'],
        'cyclone' => ['en' => 'Cyclone', 'bn' => 'ঘূর্ণিঝড়'],
        'hailstorm' => ['en' => 'Hailstorm', 'bn' => 'শিলাবৃষ্টি'],
        'drought' => ['en' => 'Drought', 'bn' => 'খরা'],
        'cold_wave' => ['en' => 'Cold wave', 'bn' => 'শৈত্যপ্রবাহ'],
    ],

    // What the farmer picks from pictures. `default_pct` seeds the slider.
    'damage_types' => [
        'submerged' => ['en' => 'Under water', 'bn' => 'পানিতে ডুবে গেছে', 'default_pct' => 60],
        'washed_away' => ['en' => 'Washed away', 'bn' => 'ভেসে গেছে', 'default_pct' => 90],
        'lodging' => ['en' => 'Plants flattened', 'bn' => 'গাছ হেলে পড়েছে', 'default_pct' => 40],
        'hail' => ['en' => 'Hail damage', 'bn' => 'শিলায় নষ্ট', 'default_pct' => 50],
        'dried' => ['en' => 'Dried out', 'bn' => 'শুকিয়ে গেছে', 'default_pct' => 50],
        'cold_injury' => ['en' => 'Cold injury', 'bn' => 'শীতে নষ্ট', 'default_pct' => 30],
        'sand_cast' => ['en' => 'Sand or silt cover', 'bn' => 'বালু/পলি জমেছে', 'default_pct' => 70],
        'other' => ['en' => 'Other', 'bn' => 'অন্যান্য', 'default_pct' => 30],
    ],

    // Tk per kg used when neither DAM nor the crop's reference price is known.
    'fallback_price_per_kg' => (float) env('DISASTER_FALLBACK_PRICE_PER_KG', 30),

    // Reports stay open this many days after an event's end date.
    'report_grace_days' => (int) env('DISASTER_REPORT_GRACE_DAYS', 15),

    'photos' => [
        'max' => 4,
        'max_side' => 1600,
        'quality' => 82,
        'disk' => 'local', // private: storage/app/private, never web-served
    ],

    // Weather → suggested event: a district is suggested when enough of its fields are at high risk.
    'suggest' => [
        'min_high_risk_fields' => (int) env('DISASTER_SUGGEST_MIN_FIELDS', 3),
        'min_high_risk_share' => (float) env('DISASTER_SUGGEST_MIN_SHARE', 0.3),
        // Weather alert code → event type, in order of preference.
        'alert_types' => ['heavy_rain' => 'flood', 'storm' => 'cyclone', 'heat' => 'drought', 'dry' => 'drought'],
    ],
];
