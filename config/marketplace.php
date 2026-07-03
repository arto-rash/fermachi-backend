<?php

// Marketplace business rules in one place (see FLOWS.md for the full model).
return [
    // Customer cancellation of an ACCEPTED job is free until this many hours
    // before the scheduled start; after that a fee applies (TaskRabbit-style).
    'free_cancel_window_hours' => env('MARKET_FREE_CANCEL_WINDOW_HOURS', 6),

    // Late-cancellation fee as a percent of the agreed price.
    'late_cancel_fee_percent' => env('MARKET_LATE_CANCEL_FEE_PERCENT', 15),

    // A job may be started at most this many hours before its scheduled time.
    'start_window_hours' => env('MARKET_START_WINDOW_HOURS', 2),

    // Platform commission is charged to the SELLER only:
    //  - seller_commission (a.k.a. commission_rate) is deducted from the
    //    provider's payout (provider nets base × (1 − rate));
    //  - buyer_commission is added on top of the price the buyer pays
    //    (buyer owes base × (1 + rate)). It is 0, so the buyer pays exactly the
    //    agreed price with no service fee.
    // At 0.20 seller / 0 buyer the platform takes 20% of every transaction, all
    // from the seller. The mechanism stays two-sided so a buyer fee could be
    // reintroduced by config alone. Cancellation penalty fees are NOT marked up
    // (see Booking::totalDue).
    'commission_rate' => (float) env('MARKET_COMMISSION_RATE', 0.20),
    'buyer_commission_rate' => (float) env('MARKET_BUYER_COMMISSION_RATE', 0.00),

    // "Premium" listing promotion: a flat fee buys this many days at the top of
    // discovery. It lapses afterwards; the owner re-buys to extend.
    'premium_monthly_price' => (float) env('MARKET_PREMIUM_MONTHLY_PRICE', 5),
    'premium_period_days' => (int) env('MARKET_PREMIUM_PERIOD_DAYS', 30),
];
