<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'atlas' => [
        'url' => env('ATLAS_URL', 'https://atlas.zohirrayhan.com'),
        'key' => env('ATLAS_API_KEY'),
    ],

    // Crop Guard's own classifier (ml/serve). Empty URL = not deployed: scans use Nova, then the colour check.
    'vision' => [
        'url' => env('VISION_URL'),
        'token' => env('VISION_TOKEN'),
        // Two tries at this timeout plus Nova's 45 s must stay under AnalyzeScan's 85 s.
        'timeout' => (int) env('VISION_TIMEOUT', 15),
        // Crops the deployed model was trained on; other crops go straight to Nova.
        'crops' => array_filter(explode(',', (string) env('VISION_CROPS', 'rice'))),
    ],

    'nova' => [
        'url' => env('NOVA_URL', 'https://nova.zohirrayhan.me/v1'),
        'key' => env('NOVA_API_KEY'),
    ],

    // ---- WS4 -----------------------------------------------------------------------------------
    // Fallback forecast when Atlas fails. Free, keyless, non-commercial terms (10k calls/day).
    'open_meteo' => [
        'url' => env('OPEN_METEO_URL', 'https://api.open-meteo.com/v1'),
        'timeout' => (int) env('OPEN_METEO_TIMEOUT', 8),
    ],

    // Circuit breaker for the primary weather source: after N failures, skip it for M seconds.
    'weather_breaker' => [
        'failures' => (int) env('WEATHER_BREAKER_FAILURES', 3),
        'cooldown' => (int) env('WEATHER_BREAKER_COOLDOWN', 300),
        'sync_budget' => (int) env('WEATHER_SYNC_BUDGET', 1500), // seconds for the hourly all-fields sync
    ],

    // Daily agroclimatology history (community=AG), ~0.5° grid, from 1981.
    'nasa_power' => [
        'url' => env('NASA_POWER_URL', 'https://power.larc.nasa.gov/api/temporal/daily/point'),
        'timeout' => (int) env('NASA_POWER_TIMEOUT', 30),
    ],

    // SMS: "log" (default, writes to the log) or "http" (a BD gateway). Presets fill in the
    // gateway's URL and parameter names; any SMS_PARAM_* overrides a preset.
    'sms' => [
        'driver' => env('SMS_DRIVER', 'log'),
        'preset' => env('SMS_PRESET'), // sms_net_bd | bulksmsbd | null (generic)
        'url' => env('SMS_URL'),
        'method' => env('SMS_METHOD'), // GET or POST
        'api_key' => env('SMS_API_KEY'),
        'sender_id' => env('SMS_SENDER_ID'),
        'params' => array_filter([
            'api_key' => env('SMS_PARAM_API_KEY'),
            'to' => env('SMS_PARAM_TO'),
            'message' => env('SMS_PARAM_MESSAGE'),
            'sender_id' => env('SMS_PARAM_SENDER_ID'),
        ]),
        'extra' => json_decode((string) env('SMS_EXTRA_PARAMS', '{}'), true) ?: [],
        'timeout' => (int) env('SMS_TIMEOUT', 10),
    ],

    // Sentinel-2 NDVI via the Copernicus Data Space Statistical API. Off when the id is missing.
    'copernicus' => [
        'client_id' => env('COPERNICUS_CLIENT_ID'),
        'client_secret' => env('COPERNICUS_CLIENT_SECRET'),
        'token_url' => env('COPERNICUS_TOKEN_URL', 'https://identity.dataspace.copernicus.eu/auth/realms/CDSE/protocol/openid-connect/token'),
        'stats_url' => env('COPERNICUS_STATS_URL', 'https://sh.dataspace.copernicus.eu/api/v1/statistics'),
        'timeout' => (int) env('COPERNICUS_TIMEOUT', 30),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
