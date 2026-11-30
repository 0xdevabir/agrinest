<?php

// SMS templates. Bangla is what is sent; keep each under 70 characters where possible (1 SMS part).
return [
    'scan_verdict' => 'AgriNest: আপনার ":field" জমির স্ক্যান দেখেছেন কৃষি কর্মকর্তা। ফলাফল: :verdict। পরামর্শ অ্যাপে দেখুন।',
    'weather_high' => 'AgriNest সতর্কতা: ":field" জমিতে আগামী কয়েক দিন খারাপ আবহাওয়ার ঝুঁকি। নালা পরিষ্কার রাখুন, স্প্রে করবেন না।',
    'offer_accepted' => 'AgriNest: আপনার :crop এর প্রস্তাব (:qty কেজি, :price টাকা/কেজি) গ্রহণ করা হয়েছে।',
    'offer_countered' => 'AgriNest: :crop এর প্রস্তাবে নতুন দাম এসেছে: :qty কেজি, :price টাকা/কেজি। অ্যাপে উত্তর দিন।',
    'assistant_answer' => 'AgriNest: আপনার প্রশ্নের উত্তর দিয়েছেন কৃষি কর্মকর্তা। অ্যাপের "কৃষি বন্ধু" তে দেখুন।',
    'outbreak_nearby' => 'AgriNest সতর্কতা: আপনার এলাকায় :km কিমির মধ্যে :disease শনাক্ত হয়েছে। পাতা পরীক্ষা করুন, প্রয়োজনে স্ক্যান করুন।',
    'disaster_report' => 'AgriNest: :event। ক্ষতি হলে ২ মিনিটে রিপোর্ট করুন — অ্যাপে "দুর্যোগ সুরক্ষা"।',

    'verdicts' => [
        'healthy' => 'সুস্থ',
        'watch' => 'নজরে রাখুন',
        'treat' => 'চিকিৎসা দরকার',
        'urgent' => 'জরুরি',
    ],
];
