<?php

/*
 * The 64 districts of Bangladesh in their 8 divisions. The English name is the
 * canonical value stored on users, fields and posts: officers are matched to
 * land by exact district, so free text must never reach the database.
 * Aliases are older or common spellings that normalise to the canonical name.
 */
return [
    'divisions' => [
        'barishal' => ['en' => 'Barishal', 'bn' => 'বরিশাল'],
        'chattogram' => ['en' => 'Chattogram', 'bn' => 'চট্টগ্রাম'],
        'dhaka' => ['en' => 'Dhaka', 'bn' => 'ঢাকা'],
        'khulna' => ['en' => 'Khulna', 'bn' => 'খুলনা'],
        'mymensingh' => ['en' => 'Mymensingh', 'bn' => 'ময়মনসিংহ'],
        'rajshahi' => ['en' => 'Rajshahi', 'bn' => 'রাজশাহী'],
        'rangpur' => ['en' => 'Rangpur', 'bn' => 'রংপুর'],
        'sylhet' => ['en' => 'Sylhet', 'bn' => 'সিলেট'],
    ],

    'districts' => [
        ['en' => 'Barguna', 'bn' => 'বরগুনা', 'division' => 'barishal'],
        ['en' => 'Barishal', 'bn' => 'বরিশাল', 'division' => 'barishal', 'aliases' => ['Barisal']],
        ['en' => 'Bhola', 'bn' => 'ভোলা', 'division' => 'barishal'],
        ['en' => 'Jhalokati', 'bn' => 'ঝালকাঠি', 'division' => 'barishal', 'aliases' => ['Jhalakati', 'Jhalokathi']],
        ['en' => 'Patuakhali', 'bn' => 'পটুয়াখালী', 'division' => 'barishal'],
        ['en' => 'Pirojpur', 'bn' => 'পিরোজপুর', 'division' => 'barishal'],

        ['en' => 'Bandarban', 'bn' => 'বান্দরবান', 'division' => 'chattogram'],
        ['en' => 'Brahmanbaria', 'bn' => 'ব্রাহ্মণবাড়িয়া', 'division' => 'chattogram'],
        ['en' => 'Chandpur', 'bn' => 'চাঁদপুর', 'division' => 'chattogram'],
        ['en' => 'Chattogram', 'bn' => 'চট্টগ্রাম', 'division' => 'chattogram', 'aliases' => ['Chittagong']],
        ['en' => 'Cumilla', 'bn' => 'কুমিল্লা', 'division' => 'chattogram', 'aliases' => ['Comilla']],
        ['en' => "Cox's Bazar", 'bn' => 'কক্সবাজার', 'division' => 'chattogram', 'aliases' => ['Coxs Bazar', 'Cox Bazar', 'Coxsbazar']],
        ['en' => 'Feni', 'bn' => 'ফেনী', 'division' => 'chattogram'],
        ['en' => 'Khagrachhari', 'bn' => 'খাগড়াছড়ি', 'division' => 'chattogram', 'aliases' => ['Khagrachari']],
        ['en' => 'Lakshmipur', 'bn' => 'লক্ষ্মীপুর', 'division' => 'chattogram', 'aliases' => ['Laxmipur']],
        ['en' => 'Noakhali', 'bn' => 'নোয়াখালী', 'division' => 'chattogram'],
        ['en' => 'Rangamati', 'bn' => 'রাঙ্গামাটি', 'division' => 'chattogram', 'aliases' => ['রাঙামাটি']],

        ['en' => 'Dhaka', 'bn' => 'ঢাকা', 'division' => 'dhaka'],
        ['en' => 'Faridpur', 'bn' => 'ফরিদপুর', 'division' => 'dhaka'],
        ['en' => 'Gazipur', 'bn' => 'গাজীপুর', 'division' => 'dhaka'],
        ['en' => 'Gopalganj', 'bn' => 'গোপালগঞ্জ', 'division' => 'dhaka'],
        ['en' => 'Kishoreganj', 'bn' => 'কিশোরগঞ্জ', 'division' => 'dhaka'],
        ['en' => 'Madaripur', 'bn' => 'মাদারীপুর', 'division' => 'dhaka'],
        ['en' => 'Manikganj', 'bn' => 'মানিকগঞ্জ', 'division' => 'dhaka'],
        ['en' => 'Munshiganj', 'bn' => 'মুন্সিগঞ্জ', 'division' => 'dhaka'],
        ['en' => 'Narayanganj', 'bn' => 'নারায়ণগঞ্জ', 'division' => 'dhaka'],
        ['en' => 'Narsingdi', 'bn' => 'নরসিংদী', 'division' => 'dhaka'],
        ['en' => 'Rajbari', 'bn' => 'রাজবাড়ী', 'division' => 'dhaka'],
        ['en' => 'Shariatpur', 'bn' => 'শরীয়তপুর', 'division' => 'dhaka'],
        ['en' => 'Tangail', 'bn' => 'টাঙ্গাইল', 'division' => 'dhaka'],

        ['en' => 'Bagerhat', 'bn' => 'বাগেরহাট', 'division' => 'khulna'],
        ['en' => 'Chuadanga', 'bn' => 'চুয়াডাঙ্গা', 'division' => 'khulna'],
        ['en' => 'Jashore', 'bn' => 'যশোর', 'division' => 'khulna', 'aliases' => ['Jessore']],
        ['en' => 'Jhenaidah', 'bn' => 'ঝিনাইদহ', 'division' => 'khulna', 'aliases' => ['Jhenaidaha']],
        ['en' => 'Khulna', 'bn' => 'খুলনা', 'division' => 'khulna'],
        ['en' => 'Kushtia', 'bn' => 'কুষ্টিয়া', 'division' => 'khulna'],
        ['en' => 'Magura', 'bn' => 'মাগুরা', 'division' => 'khulna'],
        ['en' => 'Meherpur', 'bn' => 'মেহেরপুর', 'division' => 'khulna'],
        ['en' => 'Narail', 'bn' => 'নড়াইল', 'division' => 'khulna'],
        ['en' => 'Satkhira', 'bn' => 'সাতক্ষীরা', 'division' => 'khulna'],

        ['en' => 'Jamalpur', 'bn' => 'জামালপুর', 'division' => 'mymensingh'],
        ['en' => 'Mymensingh', 'bn' => 'ময়মনসিংহ', 'division' => 'mymensingh'],
        ['en' => 'Netrokona', 'bn' => 'নেত্রকোণা', 'division' => 'mymensingh', 'aliases' => ['Netrakona', 'নেত্রকোনা']],
        ['en' => 'Sherpur', 'bn' => 'শেরপুর', 'division' => 'mymensingh'],

        ['en' => 'Bogura', 'bn' => 'বগুড়া', 'division' => 'rajshahi', 'aliases' => ['Bogra']],
        ['en' => 'Chapainawabganj', 'bn' => 'চাঁপাইনবাবগঞ্জ', 'division' => 'rajshahi', 'aliases' => ['Chapai Nawabganj', 'Nawabganj']],
        ['en' => 'Joypurhat', 'bn' => 'জয়পুরহাট', 'division' => 'rajshahi', 'aliases' => ['Jaipurhat']],
        ['en' => 'Naogaon', 'bn' => 'নওগাঁ', 'division' => 'rajshahi'],
        ['en' => 'Natore', 'bn' => 'নাটোর', 'division' => 'rajshahi'],
        ['en' => 'Pabna', 'bn' => 'পাবনা', 'division' => 'rajshahi'],
        ['en' => 'Rajshahi', 'bn' => 'রাজশাহী', 'division' => 'rajshahi'],
        ['en' => 'Sirajganj', 'bn' => 'সিরাজগঞ্জ', 'division' => 'rajshahi'],

        ['en' => 'Dinajpur', 'bn' => 'দিনাজপুর', 'division' => 'rangpur'],
        ['en' => 'Gaibandha', 'bn' => 'গাইবান্ধা', 'division' => 'rangpur'],
        ['en' => 'Kurigram', 'bn' => 'কুড়িগ্রাম', 'division' => 'rangpur'],
        ['en' => 'Lalmonirhat', 'bn' => 'লালমনিরহাট', 'division' => 'rangpur'],
        ['en' => 'Nilphamari', 'bn' => 'নীলফামারী', 'division' => 'rangpur'],
        ['en' => 'Panchagarh', 'bn' => 'পঞ্চগড়', 'division' => 'rangpur'],
        ['en' => 'Rangpur', 'bn' => 'রংপুর', 'division' => 'rangpur'],
        ['en' => 'Thakurgaon', 'bn' => 'ঠাকুরগাঁও', 'division' => 'rangpur'],

        ['en' => 'Habiganj', 'bn' => 'হবিগঞ্জ', 'division' => 'sylhet'],
        ['en' => 'Moulvibazar', 'bn' => 'মৌলভীবাজার', 'division' => 'sylhet', 'aliases' => ['Maulvibazar', 'Moulvi Bazar']],
        ['en' => 'Sunamganj', 'bn' => 'সুনামগঞ্জ', 'division' => 'sylhet'],
        ['en' => 'Sylhet', 'bn' => 'সিলেট', 'division' => 'sylhet'],
    ],
];
