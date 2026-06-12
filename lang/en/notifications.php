<?php

// Notification copy, localized per recipient. Mirrors the mobile i18n
// `notifications.type*` strings so every surface reads identically.
return [
    'open_request' => [
        'title' => 'New request nearby',
        'body' => 'New request nearby: :category. Take a look and claim the work.',
        'body_generic' => 'A new request was posted near you.',
    ],
    'request_claimed' => [
        'title' => 'Your request was accepted',
        'body' => 'A provider took your request :reference. Agree on the price now.',
    ],
    'booking_requested' => [
        'title' => 'New booking request',
        'body' => ':reference — you have a new booking request.',
    ],
    'booking_accepted' => [
        'title' => 'Your booking was accepted',
        'body' => ':reference was accepted.',
    ],
    'price_proposed' => [
        'title' => 'New price proposal',
        'body' => 'Proposal for :reference: :price :currency. Agree or counter-offer.',
    ],
    'price_agreed' => [
        'title' => 'Price agreed',
        'body' => 'Price for :reference: :price :currency.',
    ],
    'booking_cancelled' => [
        'title' => 'Booking cancelled',
        'body' => ':reference was cancelled by the customer.',
        'body_with_fee' => ':reference was cancelled late by the customer. A cancellation fee of :fee :currency applies.',
    ],
    'booking_completed' => [
        'title' => 'Job completed',
        'body' => ':reference is complete. Amount due: :price :currency.',
        'body_no_price' => ':reference is complete.',
    ],
    'booking_withdrawn' => [
        'title' => 'Provider withdrew',
        'body' => 'The provider withdrew from :reference.',
        'body_reopened' => 'The provider withdrew from :reference. Your request is open again for other providers.',
    ],
    'booking_expired' => [
        'title' => 'Request expired',
        'body' => ':reference was not accepted before its scheduled time and has expired. You can post it again.',
    ],
];
