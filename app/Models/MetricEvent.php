<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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

    /** The signed-in member behind the event, when there was one. */
    /**
     * SQL condition on `metric_events` leaving out test accounts' devices: any
     * device that was ever signed in as one, before or after the sign-in.
     */
    public const REAL_SQL = "(metric_events.visitor_id IS NULL OR metric_events.visitor_id NOT IN (
        SELECT t.visitor_id FROM metric_events t JOIN users u ON u.id = t.user_id
        WHERE u.is_test AND t.visitor_id IS NOT NULL))";

    public function scopeReal(\Illuminate\Database\Eloquent\Builder $q): \Illuminate\Database\Eloquent\Builder
    {
        return $q->whereRaw(self::REAL_SQL);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Readable client description for the admin visitor log: which device it
     * was, and whether the page was opened inside another app's browser
     * (a WhatsApp/Instagram link) — the most telling signal for whether the
     * traffic came from a share rather than a crawler.
     *
     * @return array{device: string, os: string, in_app: bool}
     */
    public static function describeClient(?string $userAgent, ?string $platform = null): array
    {
        $ua = (string) $userAgent;

        if ($platform === 'mobile') {
            return ['device' => 'Fermachi', 'os' => str_contains($ua, 'Darwin') ? 'iOS' : 'Android', 'in_app' => false];
        }

        // Android WebView (`; wv)`) or a named in-app browser.
        $inApp = str_contains($ua, '; wv)')
            || (bool) preg_match('/\b(FBAN|FBAV|FB_IAB|Instagram|Line\/|MicroMessenger|Snapchat|TikTok|GSA)\b/i', $ua);

        $os = '–';
        $device = '–';

        if (preg_match('/Android (\d+)[^;]*; ([^;)]+?)(?: Build|\))/', $ua, $m)) {
            $os = "Android {$m[1]}";
            $device = trim($m[2]);
        } elseif (str_contains($ua, 'iPhone')) {
            $os = 'iOS';
            $device = 'iPhone';
        } elseif (str_contains($ua, 'iPad')) {
            $os = 'iPadOS';
            $device = 'iPad';
        } elseif (str_contains($ua, 'Macintosh')) {
            $os = 'macOS';
            $device = 'Mac';
        } elseif (str_contains($ua, 'Windows')) {
            $os = 'Windows';
            $device = 'PC';
        } elseif (str_contains($ua, 'Linux')) {
            $os = 'Linux';
            $device = 'PC';
        }

        return ['device' => $device, 'os' => $os, 'in_app' => $inApp];
    }

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }
}
