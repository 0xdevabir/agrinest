<?php

/*
 * F1 fertilizer calculator. Doses are NUTRIENTS per hectare from a cited BRRI/BARC source,
 * converted to products by their nutrient content. Nothing here comes from the AI.
 *
 * Only crops and seasons with a cited source are listed. Before adding one, copy the medium-
 * fertility row from the BARC Fertilizer Recommendation Guide 2018 (FRG) or the BRRI/BARI
 * handbook and put the reference in 'source'. Crops not listed tell the farmer to ask the SAAO.
 */
return [
    'recommendations' => [
        'rice' => [
            'boro' => [
                'bn' => 'বোরো', 'en' => 'Boro',
                // kg per hectare: N, P2O5, K2O, S, Zn
                'nutrients' => ['n' => 120, 'p2o5' => 60, 'k2o' => 40, 's' => 10, 'zn' => 5],
                'source' => 'BRRI fertilizer management for BRRI dhan29 (Boro), as used in BAU research (ageconsearch.umn.edu record 276612)',
                'basal' => ['tsp', 'mop', 'gypsum', 'zinc'],
                // Urea in three equal splits, days after transplanting.
                'urea_splits' => [15, 30, 45],
            ],
        ],
    ],

    // Share of each nutrient in the product sold to farmers.
    'products' => [
        'urea' => ['bn' => 'ইউরিয়া', 'en' => 'Urea', 'nutrient' => 'n', 'share' => 0.46, 'bag_kg' => 50],
        'tsp' => ['bn' => 'টিএসপি', 'en' => 'TSP', 'nutrient' => 'p2o5', 'share' => 0.46, 'bag_kg' => 50],
        'mop' => ['bn' => 'এমওপি (পটাশ)', 'en' => 'MoP (potash)', 'nutrient' => 'k2o', 'share' => 0.60, 'bag_kg' => 50],
        'gypsum' => ['bn' => 'জিপসাম', 'en' => 'Gypsum', 'nutrient' => 's', 'share' => 0.18, 'bag_kg' => 50],
        'zinc' => ['bn' => 'দস্তা (জিংক সালফেট মনোহাইড্রেট)', 'en' => 'Zinc sulphate (monohydrate)', 'nutrient' => 'zn', 'share' => 0.36, 'bag_kg' => null],
    ],

    // Government-fixed farmer prices (Tk/kg). Dealers often charge more: the page says so.
    'prices' => [
        'as_of' => '2025-08',
        'source' => 'Ministry of Agriculture fixed retail rates as reported by The Financial Express, Aug 2025',
        'tk_per_kg' => ['urea' => 27, 'tsp' => 27, 'mop' => 20],
    ],
];
