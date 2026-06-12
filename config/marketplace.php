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

    // Platform commission taken on every payment, as a fraction (0.05 = 5%).
    // The buyer pays the full amount; the provider's payout is net of this.
    'commission_rate' => (float) env('MARKET_COMMISSION_RATE', 0.05),
];
