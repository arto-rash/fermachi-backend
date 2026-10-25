<?php

// Marketplace business rules in one place (see FLOWS.md for the full model).
return [
    // MARKET (disabled): the general marketplace (listings, Bazar, ordering a
    // listing, open requests, selling) is switched off while Fermachi is a
    // tractor-sharing app. Off unless MARKET_ENABLED=true; the test suite
    // turns it on so the dormant code stays covered. Every spot that reads it
    // is tagged "MARKET (disabled)".
    'market_enabled' => (bool) env('MARKET_ENABLED', false),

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
    //  - the buyer pays NO commission (buyer_commission_rate = 0), so the buyer
    //    owes exactly the agreed price. The field stays configurable in case a
    //    buyer-side service fee is ever reintroduced.
    // At 0.20 seller / 0 buyer the platform takes 20% from the seller's payout.
    // Cancellation penalty fees are NOT marked up (see Booking::totalDue).
    'commission_rate' => (float) env('MARKET_COMMISSION_RATE', 0.20),
    'buyer_commission_rate' => (float) env('MARKET_BUYER_COMMISSION_RATE', 0.0),

    // "Premium" listing promotion: a flat fee buys this many days at the top of
    // discovery. It lapses afterwards; the owner re-buys to extend.
    'premium_monthly_price' => (float) env('MARKET_PREMIUM_MONTHLY_PRICE', 5),
    'premium_period_days' => (int) env('MARKET_PREMIUM_PERIOD_DAYS', 30),

    // Discovery rotates once a day so the same listings do not always lead.
    // A member's listing younger than this keeps the newest-first spotlight;
    // older ones take turns at the top (see FLOWS.md → "Marketplace ordering").
    'new_listing_boost_days' => (int) env('MARKET_NEW_LISTING_BOOST_DAYS', 3),

    // FermachiAI subscription (AI PAYWALL, removed 21 Oct 2026: AI is free;
    // AiSubscriptionController is unrouted).
    'ai_monthly_price' => (float) env('MARKET_AI_MONTHLY_PRICE', 5),
    'ai_period_days' => (int) env('MARKET_AI_PERIOD_DAYS', 30),

    // Timed auctions (Hərrac). See FLOWS.md → "Hərrac (auctions)".
    'auction' => [
        // Seller-side commission on the hammer price (the buyer pays the hammer only).
        'commission_rate' => (float) env('MARKET_AUCTION_COMMISSION_RATE', 0.05),
        // Durations a seller can pick, in days. The clock starts at approval.
        'durations' => [3, 5, 7, 10, 14],
        // How many times one lot may go to auction: the first run plus each
        // relist. An admin can raise it per listing when there is a reason.
        'max_runs' => (int) env('MARKET_AUCTION_MAX_RUNS', 3),
        'min_starting_price' => (int) env('MARKET_AUCTION_MIN_START', 5),
        'max_amount' => 9_999_999,
        // A bid inside the last N minutes pushes the close out to now + N minutes.
        'anti_snipe_minutes' => (int) env('MARKET_AUCTION_ANTI_SNIPE_MINUTES', 2),
        // How long the seller has to accept the top bid when the reserve is not met.
        'reserve_decision_hours' => (int) env('MARKET_AUCTION_RESERVE_DECISION_HOURS', 48),
        // How long the winner has to fund escrow; then the order lapses.
        'payment_due_days' => (int) env('MARKET_AUCTION_PAYMENT_DUE_DAYS', 3),
        'payment_reminder_hours' => (int) env('MARKET_AUCTION_PAYMENT_REMINDER_HOURS', 24),
        // Watchers and trailing bidders hear about a lot this long before it closes.
        'ending_soon_minutes' => (int) env('MARKET_AUCTION_ENDING_SOON_MINUTES', 60),
        // How far ahead a seller may schedule the start.
        'max_schedule_days' => 30,
        // The key components a lot's condition report rates, and the ratings
        // it may give them. A buyer who cannot inspect in person is buying
        // this table, so it is fixed rather than free text.
        'condition_components' => ['engine', 'transmission', 'hydraulics', 'undercarriage', 'cab_electrics', 'tyres'],
        'condition_ratings' => ['works', 'repair', 'broken', 'unknown'],
        // How far ahead a new sale is scheduled by default.
        'event_lead_days' => (int) env('MARKET_AUCTION_EVENT_LEAD_DAYS', 60),
        // Bid increment by current price: [lower bound inclusive, increment]. Whole manat.
        'increments' => [
            [0, 5], [100, 10], [500, 25], [1000, 50], [5000, 100],
            [10000, 250], [25000, 500], [50000, 1000],
        ],
    ],

    // Tractor jobs (FLOWS.md "Traktor işi"): year-ahead tractor work booked
    // by farmers, offered by owners, driven by operators.
    'tractor' => [
        // Farmers can post jobs only once this is on; owners and operators can
        // onboard before.
        'enabled' => (bool) env('MARKET_TRACTOR_ENABLED', false),
        // Taken from the provider side; the farmer pays the agreed price.
        'commission_rate' => (float) env('MARKET_TRACTOR_COMMISSION_RATE', 0.10),
        // Cash and bank transfer only for now; card ("Tezliklə") comes back
        // when this is on.
        'card_payments' => (bool) env('MARKET_TRACTOR_CARD_PAYMENTS', false),
        'default_radius_km' => (int) env('MARKET_TRACTOR_DEFAULT_RADIUS_KM', 50),
        'max_months_ahead' => 12,
        'max_window_days' => 60,
        'min_hectares' => 0.5,
        // Escrow is due this many days before the work starts.
        'funding_lead_days' => 3,
        // Free cancellation until this many days before the start.
        'free_cancel_days' => 7,
        'late_cancel_fee_percent' => 15,
        'invite_ttl_hours' => 48,
        'notify_max_recipients' => 50,
        'working_days_per_month' => 26,
        // Planning: ha/day assumed for a tractor with none set (shown as an estimate).
        'default_ha_per_day' => (float) env('MARKET_TRACTOR_DEFAULT_HA_PER_DAY', 15),
        // Cutover: these categories keep the old open-request flow even though
        // their children are tractor works (drones spray too).
        'legacy_request_slugs' => ['spraying'],
    ],

    // The admin work inbox (see FLOWS.md → "Admin inbox and audit"): how long
    // something may sit before it is flagged for an admin to look at.
    'admin' => [
        // Tractor jobs: flag no operator / no offers this many days ahead.
        'tractor_alert_days' => (int) env('MARKET_ADMIN_TRACTOR_ALERT_DAYS', 3),
        // Escrow funded, start time this many hours gone, job not started.
        'overdue_start_hours' => (int) env('MARKET_ADMIN_OVERDUE_START_HOURS', 24),
        // Provider marked done this long ago and the buyer has not confirmed.
        'awaiting_confirmation_hours' => (int) env('MARKET_ADMIN_AWAITING_CONFIRMATION_HOURS', 72),
        // Funded this many days ago and still not done.
        'stale_days' => (int) env('MARKET_ADMIN_STALE_DAYS', 7),
        // A failed payment this recent on an order that is still unfunded.
        'failed_payment_days' => (int) env('MARKET_ADMIN_FAILED_PAYMENT_DAYS', 7),
        // A won lot whose payment falls due within this many hours.
        'auction_payment_due_hours' => (int) env('MARKET_ADMIN_AUCTION_PAYMENT_DUE_HOURS', 24),
        // A draft sale that starts within this many days.
        'sale_unpublished_days' => (int) env('MARKET_ADMIN_SALE_UNPUBLISHED_DAYS', 7),
    ],

    // Admin traffic stats are bucketed in this timezone (hour/day boundaries).
    'stats_timezone' => env('MARKET_STATS_TIMEZONE', 'Asia/Baku'),

    // Imported partner catalogue (tapagro.az). These listings are referral-only:
    // they render as normal cards and link out, and every transactable path
    // rejects them server-side. See App\Services\Tapagro.
    'tapagro' => [
        'enabled' => (bool) env('TAPAGRO_ENABLED', true),
        'base_url' => env('TAPAGRO_BASE_URL', 'https://api.tapagro.az/tapagro/api'),
        // Their API demands a three-letter code and 400s without the header.
        'language' => env('TAPAGRO_LANGUAGE', 'AZE'),
        'page_size' => (int) env('TAPAGRO_PAGE_SIZE', 100),
        'timeout' => (int) env('TAPAGRO_TIMEOUT', 30),
        // Identify ourselves so their operators can see who is calling.
        'user_agent' => env('TAPAGRO_USER_AGENT', 'FermachiBot/1.0 (+https://fermachi.com; catalogue referral sync)'),
        // Optional outbound proxy, e.g. "http://user:pass@host:3128". Tapagro
        // refuses connections from some hosting ranges (our Hetzner/FI server
        // times out at the TCP level while a local machine connects fine), so
        // the sync can be routed through a host they do answer. Unset means a
        // direct connection. Run `tapagro:sync --check` to test one.
        'proxy' => env('TAPAGRO_PROXY') ?: null,
        // How long an enriched detail record is trusted before we refetch it.
        'detail_ttl_hours' => (int) env('TAPAGRO_DETAIL_TTL_HOURS', 24),
        // Seconds to wait before each attempt at a failed page. Rides out the
        // short outages that would otherwise abandon a whole run.
        'retry_waits' => [0, 3, 10],
    ],
];
