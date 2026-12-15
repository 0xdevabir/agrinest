<?php

return [
    'auth' => [
        'failed' => 'Wrong mobile number or password.',
        'throttled' => 'Too many attempts. Try again in :minutes minutes.',
        'demo_off' => 'Demo sign-in is turned off.',
        'demo_missing' => 'There is no demo account for this role.',
        'expired' => 'Your session has ended. Please sign in again.',
        'government_provisioned' => 'Government buyer accounts are created by the ministry. Choose broker or company.',
        'otp_sent' => 'If this number has an account, a 6-digit code is on its way by SMS.',
        'otp_invalid' => 'The code is wrong or has expired. Ask for a new one.',
        'otp_wait' => 'A code was sent just now. Try again in :minutes minutes.',
        'password_reset' => 'Password changed. You are signed in.',
    ],
    'broadcast' => [
        'daily_limit' => 'You can send :n advisories a day. Try again tomorrow.',
        'nobody' => 'No farmers match these choices.',
    ],
    'incentive' => [
        'bad_range' => 'The largest land size must be at least the smallest.',
        'not_approved' => 'Approve this farmer before handing over.',
    ],
    'phone' => [
        'invalid' => 'Enter an 11-digit Bangladeshi mobile number, like 017XXXXXXXX.',
    ],
    'district' => [
        'invalid' => 'Choose a district from the list.',
    ],
    'market' => [
        'only_farmers_list' => 'Only farmers can list produce.',
        'only_buyers_post' => 'Only buyers can post a buy request.',
        'only_buyers_bid' => 'Only buyers can bid.',
        'only_farmers_sell' => 'Only farmers can sell to a buy post.',
        'listing_closed' => 'This listing is closed.',
        'post_closed' => 'This buy post is closed.',
        'duplicate_bid' => 'You already have an active bid here.',
        'duplicate_offer' => 'You already have an active offer here.',
        'offer_closed' => 'This offer is already closed.',
        'not_your_turn' => 'Waiting for the other side to answer.',
        'deal_closed' => 'This deal is no longer open.',
        'not_enough' => 'Not enough quantity left for this deal.',
    ],
    'claim' => [
        'phone_taken' => 'This phone number belongs to another account.',
        'other_district' => 'This farmer is registered in another district.',
        'has_agent' => 'This farmer already works with another agent.',
        'sent' => 'Request sent. The farmer must approve it in the app.',
        'closed' => 'This request has already been answered.',
    ],
    'scan' => [
        'already_reviewed' => 'This scan was already reviewed.',
        'key_reused' => 'This upload key was already used for another piece of land.',
    ],
    'field' => [
        'not_your_farmer' => 'This farmer is not assigned to you.',
        'crop_growing' => 'This land already has a growing crop. Harvest it first.',
        'already_harvested' => 'This crop was already harvested.',
        'outside_bd' => 'Boundary must be at least 3 points inside Bangladesh.',
        'self_intersects' => 'The boundary crosses itself. Please redraw it.',
        'bad_size' => 'That land size does not look right. Please redraw it.',
    ],
];
