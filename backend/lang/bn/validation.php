<?php

/*
 * Bangla validation messages for the rules the API uses. A rule missing here
 * falls back to English (app.fallback_locale).
 */
return [
    'accepted' => ':attribute গ্রহণ করতে হবে।',
    'after_or_equal' => ':attribute অবশ্যই :date বা তার পরের তারিখ হতে হবে।',
    'array' => ':attribute একটি তালিকা হতে হবে।',
    'before_or_equal' => ':attribute অবশ্যই :date বা তার আগের তারিখ হতে হবে।',
    'between' => [
        'array' => ':attribute-এ :min থেকে :max টি থাকতে হবে।',
        'file' => ':attribute :min থেকে :max কিলোবাইটের মধ্যে হতে হবে।',
        'numeric' => ':attribute :min থেকে :max এর মধ্যে হতে হবে।',
        'string' => ':attribute :min থেকে :max অক্ষরের মধ্যে হতে হবে।',
    ],
    'boolean' => ':attribute হ্যাঁ বা না হতে হবে।',
    'confirmed' => ':attribute মেলেনি।',
    'date' => ':attribute একটি সঠিক তারিখ নয়।',
    'exists' => 'নির্বাচিত :attribute সঠিক নয়।',
    'file' => ':attribute একটি ফাইল হতে হবে।',
    'image' => ':attribute একটি ছবি হতে হবে।',
    'in' => 'নির্বাচিত :attribute সঠিক নয়।',
    'integer' => ':attribute একটি পূর্ণ সংখ্যা হতে হবে।',
    'max' => [
        'array' => ':attribute-এ :max টির বেশি থাকতে পারবে না।',
        'file' => ':attribute :max কিলোবাইটের বেশি হতে পারবে না।',
        'numeric' => ':attribute :max এর বেশি হতে পারবে না।',
        'string' => ':attribute :max অক্ষরের বেশি হতে পারবে না।',
    ],
    'mimes' => ':attribute অবশ্যই :values ধরনের ফাইল হতে হবে।',
    'min' => [
        'array' => ':attribute-এ অন্তত :min টি থাকতে হবে।',
        'file' => ':attribute অন্তত :min কিলোবাইট হতে হবে।',
        'numeric' => ':attribute অন্তত :min হতে হবে।',
        'string' => ':attribute অন্তত :min অক্ষরের হতে হবে।',
    ],
    'numeric' => ':attribute একটি সংখ্যা হতে হবে।',
    'regex' => ':attribute সঠিক নয়।',
    'required' => ':attribute দিতে হবে।',
    'required_if' => ':other :value হলে :attribute দিতে হবে।',
    'string' => ':attribute লেখা হতে হবে।',
    'unique' => 'এই :attribute দিয়ে আগেই অ্যাকাউন্ট খোলা হয়েছে।',

    'attributes' => [
        'name' => 'নাম',
        'phone' => 'মোবাইল নম্বর',
        'password' => 'পাসওয়ার্ড',
        'role' => 'ভূমিকা',
        'buyer_type' => 'ক্রেতার ধরন',
        'organization' => 'প্রতিষ্ঠান',
        'district' => 'জেলা',
        'upazila' => 'উপজেলা',
        'village' => 'গ্রাম',
        'crop' => 'ফসল',
        'quantity_kg' => 'পরিমাণ (কেজি)',
        'price_per_kg' => 'কেজিপ্রতি দাম',
        'field_id' => 'জমি',
        'note' => 'নোট',
        'needed_by' => 'প্রয়োজনের তারিখ',
    ],
];
