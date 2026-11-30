<?php

return [
    'auth' => [
        'failed' => 'Wrong mobile number or password.',
        'throttled' => 'Too many attempts. Try again in :minutes minutes.',
        'demo_off' => 'Demo sign-in is turned off.',
        'demo_missing' => 'There is no demo account for this role.',
        'expired' => 'Your session has ended. Please sign in again.',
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
];
