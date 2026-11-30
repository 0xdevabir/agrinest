<?php

// English versions of the SMS templates (for reference and English-language users).
return [
    'scan_verdict' => 'AgriNest: an officer reviewed the scan of ":field". Result: :verdict. See the advice in the app.',
    'weather_high' => 'AgriNest alert: bad weather risk at ":field" in the next few days. Clear drains and do not spray.',
    'offer_accepted' => 'AgriNest: your :crop offer (:qty kg at Tk :price/kg) was accepted.',
    'offer_countered' => 'AgriNest: new terms on your :crop offer: :qty kg at Tk :price/kg. Reply in the app.',
    'disaster_report' => 'AgriNest: :event. If your crop was damaged, report it in 2 minutes in the app ("Disaster Shield").',

    'verdicts' => [
        'healthy' => 'healthy',
        'watch' => 'watch',
        'treat' => 'needs treatment',
        'urgent' => 'urgent',
    ],
];
