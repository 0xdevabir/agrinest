<?php

/*
 * Outbreak Radar (রোগ সতর্কতা রাডার): crop-disease early warning built on officer-verified scans.
 *
 * A "case" is one field with a scan of a tracked disease in the time window:
 *   - officer-verified (status reviewed, verdict not "healthy") counts 1.0;
 *   - a pending scan whose AI confidence is at least `ai_min_confidence` counts `ai_weight`.
 * Officer-rejected scans (verdict "healthy") never count. One field counts once per disease.
 *
 * Cases are grouped per disease with a space-time DBSCAN (haversine distance, grid prefilter).
 * A group is an outbreak when its weighted cases reach `min_cases` and at least `min_verified`
 * of them were confirmed by an officer, so the AI alone can never raise an alarm.
 */
return [
    'enabled' => (bool) env('OUTBREAK_ENABLED', true),

    'cluster' => [
        'radius_km' => (float) env('OUTBREAK_RADIUS_KM', 5),        // DBSCAN eps
        'window_days' => (int) env('OUTBREAK_WINDOW_DAYS', 14),      // only scans this recent count
        'min_cases' => (float) env('OUTBREAK_MIN_CASES', 3),         // weighted cases for an outbreak
        'min_verified' => (int) env('OUTBREAK_MIN_VERIFIED', 1),     // officer-confirmed cases required
        'ai_min_confidence' => (float) env('OUTBREAK_AI_MIN_CONFIDENCE', 0.7),
        'ai_weight' => (float) env('OUTBREAK_AI_WEIGHT', 0.5),
        'verified_weight' => 1.0,
    ],

    'alerts' => [
        'enabled' => (bool) env('OUTBREAK_ALERTS_ENABLED', true),
        // Farmers growing the same crop within the outbreak radius plus this buffer are warned.
        'buffer_km' => (float) env('OUTBREAK_ALERT_BUFFER_KM', 1),
        'sms_template' => 'outbreak_nearby',
    ],

    'privacy' => [
        // Public/aggregate views never show a point more exact than this grid (≈5.5 km).
        'round_deg' => 0.05,
        // The circle drawn for the public is at least this big and covers the rounding error.
        'min_radius_km' => 3.0,
        'blur_km' => 3.0,
    ],

    'risk' => [
        'forecast_days' => 5,
        // When a field's forecast has no night temperature, night ≈ day high minus this (BD typical 6–9 °C).
        'diurnal_range_c' => 8.0,
        // Without any forecast the weather term is unknown; this neutral value is used and labelled.
        'default_favourability' => 0.5,
        // Proximity: 1 inside the outbreak's district, then fades to 0 over this distance from its edge.
        'influence_km' => 40.0,
        // Weather alone (no outbreak nearby) still carries a little risk, so it is shown but stays low.
        'background_proximity' => 0.15,
        'levels' => ['high' => 0.6, 'medium' => 0.35, 'low' => 0.15],
        'cache_minutes' => 10,
    ],

    // How far a value may sit outside a rule's band before its score falls to 0 (linear).
    'soft' => ['night_temp' => 4, 'temp' => 4, 'humidity' => 10, 'rain_chance' => 25, 'wind_kph' => 10],

    /*
     * Diseases tracked, with the weather that favours them. Each rule scores a forecast day 0–1;
     * the day's favourability is the weighted mean, and the outlook is the mean of the next days.
     * Factors: night_temp, temp (day high), humidity (% RH), rain_chance (%), wind_kph.
     * `labels` are the AI/officer label ids that mean this disease.
     */
    'diseases' => [
        // Rice blast (Pyricularia oryzae). BRRI, "Adhunik Dhaner Chash" and BRRI Rice Knowledge Bank:
        // epidemics follow night temperatures of 20–26 °C with long dew periods / RH above 90 %,
        // cloudy drizzly weather, worst in Boro and Aman on high-N fields.
        'rice_blast' => [
            'crop' => 'rice', 'en' => 'Rice blast', 'bn' => 'ধানের ব্লাস্ট রোগ',
            'labels' => ['rice_blast', 'blast', 'leaf_blast', 'neck_blast'],
            'rules' => [
                ['factor' => 'night_temp', 'min' => 20, 'max' => 26, 'weight' => 0.4, 'en' => 'night temperature 20–26 °C', 'bn' => 'রাতের তাপমাত্রা ২০–২৬°সে'],
                ['factor' => 'humidity', 'min' => 90, 'weight' => 0.4, 'en' => 'humidity above 90 % (long leaf wetness)', 'bn' => 'আর্দ্রতা ৯০%-এর বেশি (পাতা দীর্ঘক্ষণ ভেজা)'],
                ['factor' => 'rain_chance', 'min' => 40, 'max' => 80, 'weight' => 0.2, 'en' => 'cloudy, drizzly days', 'bn' => 'মেঘলা ও গুঁড়ি গুঁড়ি বৃষ্টি'],
            ],
        ],
        // Brown spot (Bipolaris oryzae). BRRI: a disease of stressed crops — drought, poor/nutrient-poor
        // soil (low K) — with day temperatures of 25–30 °C and humid nights.
        'brown_spot' => [
            'crop' => 'rice', 'en' => 'Brown spot', 'bn' => 'বাদামি দাগ রোগ',
            'labels' => ['brown_spot', 'rice_brown_spot'],
            'rules' => [
                ['factor' => 'temp', 'min' => 25, 'max' => 30, 'weight' => 0.5, 'en' => 'day temperature 25–30 °C', 'bn' => 'দিনের তাপমাত্রা ২৫–৩০°সে'],
                ['factor' => 'rain_chance', 'max' => 30, 'weight' => 0.3, 'en' => 'dry spell (drought stress)', 'bn' => 'শুষ্ক আবহাওয়া (খরার চাপ)'],
                ['factor' => 'humidity', 'min' => 80, 'weight' => 0.2, 'en' => 'humid nights', 'bn' => 'আর্দ্র রাত'],
            ],
        ],
        // Bacterial leaf blight (Xanthomonas oryzae pv. oryzae). BRRI: spreads after storms and
        // wind-driven rain that wound leaves, flooding, and 25–34 °C; serious in Aman.
        'bacterial_leaf_blight' => [
            'crop' => 'rice', 'en' => 'Bacterial leaf blight', 'bn' => 'ধানের পাতা পোড়া রোগ (বিএলবি)',
            'labels' => ['bacterial_leaf_blight', 'blb', 'bacterial_blight', 'leaf_blight'],
            'rules' => [
                ['factor' => 'temp', 'min' => 25, 'max' => 34, 'weight' => 0.4, 'en' => 'temperature 25–34 °C', 'bn' => 'তাপমাত্রা ২৫–৩৪°সে'],
                ['factor' => 'rain_chance', 'min' => 60, 'weight' => 0.35, 'en' => 'heavy rain', 'bn' => 'ভারী বৃষ্টি'],
                ['factor' => 'wind_kph', 'min' => 20, 'weight' => 0.25, 'en' => 'storms and strong wind', 'bn' => 'ঝড় ও জোরালো বাতাস'],
            ],
        ],
        // Late blight of potato (Phytophthora infestans). BARI Tuber Crops Research Centre and DAE
        // advisories: foggy, cloudy winter spells with 10–25 °C, RH above 90 % and light rain.
        'late_blight' => [
            'crop' => 'potato', 'en' => 'Late blight of potato', 'bn' => 'আলুর নাবি ধসা রোগ',
            'labels' => ['late_blight', 'potato_late_blight'],
            'rules' => [
                ['factor' => 'temp', 'min' => 10, 'max' => 25, 'weight' => 0.4, 'en' => 'temperature 10–25 °C', 'bn' => 'তাপমাত্রা ১০–২৫°সে'],
                ['factor' => 'humidity', 'min' => 90, 'weight' => 0.35, 'en' => 'humidity above 90 % / fog', 'bn' => 'আর্দ্রতা ৯০%-এর বেশি / কুয়াশা'],
                ['factor' => 'rain_chance', 'min' => 50, 'weight' => 0.25, 'en' => 'rain or drizzle', 'bn' => 'বৃষ্টি বা গুঁড়ি বৃষ্টি'],
            ],
        ],
    ],

    'risk_levels' => [
        'high' => ['en' => 'High', 'bn' => 'উচ্চ'],
        'medium' => ['en' => 'Medium', 'bn' => 'মাঝারি'],
        'low' => ['en' => 'Low', 'bn' => 'কম'],
        'none' => ['en' => 'None', 'bn' => 'নেই'],
    ],
];
