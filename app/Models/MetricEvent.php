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

    protected $fillable = ['type', 'visitor_id', 'user_id', 'listing_id', 'platform', 'created_at'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }
}
