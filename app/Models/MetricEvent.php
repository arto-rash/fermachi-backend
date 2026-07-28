<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An append-only analytics event; see the metric_events migration for types. */
class MetricEvent extends Model
{
    public const TYPE_VISIT = 'visit';
    public const TYPE_HEARTBEAT = 'heartbeat';
    public const TYPE_LISTING_VIEW = 'listing_view';

    public const PLATFORMS = ['web', 'mobile', 'lp'];

    public $timestamps = false;

    protected $fillable = ['type', 'visitor_id', 'user_id', 'listing_id', 'platform', 'user_agent', 'created_at'];

    /**
     * Crawlers, scanners and preview fetchers execute JS too, so they would
     * fire the beacon like a person; every analytics tool filters them by
     * user agent at ingest. Browser platforms only — the native app's UA
     * (okhttp on Android) would trip the list, so mobile skips this check.
     */
    public static function isAutomatedUa(?string $userAgent): bool
    {
        $ua = strtolower((string) $userAgent);
        if ($ua === '') {
            return true; // real browsers always send one
        }
        foreach ([
            'bot', 'crawl', 'spider', 'slurp', 'headless', 'lighthouse', 'pagespeed',
            'monitor', 'uptime', 'pingdom', 'scan', 'probe',
            'curl', 'wget', 'python', 'java/', 'go-http', 'node-fetch', 'okhttp',
            'phantom', 'selenium', 'playwright', 'puppeteer', 'electron',
            'facebookexternalhit', 'whatsapp', 'telegram', 'skypeuripreview',
            'embedly', 'vkshare', 'pinterest', 'preview',
        ] as $token) {
            if (str_contains($ua, $token)) {
                return true;
            }
        }

        return false;
    }

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }
}
