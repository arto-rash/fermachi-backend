<?php

namespace App\Models;

use App\Enums\AuctionEventStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A sale: one dated auction with many lots, the unit a buyer plans around
 * ("the November machinery sale in Gəncə"). Lots take advance bids from the
 * day they are approved and all fall on the sale date, `lot_interval_seconds`
 * apart, so the endgame can actually be bid.
 */
class AuctionEvent extends Model
{
    /** @use HasFactory<\Database\Factories\AuctionEventFactory> */
    use HasFactory;

    protected $fillable = [
        'title',
        'slug',
        'description',
        'location',
        'lat',
        'lng',
        'photo_url',
        'status',
        'starts_at',
        'ends_at',
        'lot_interval_seconds',
        'inspection_note',
    ];

    protected function casts(): array
    {
        return [
            'status' => AuctionEventStatus::class,
            'lat' => 'decimal:7',
            'lng' => 'decimal:7',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $event) {
            $event->slug ??= static::uniqueSlug($event->title);
        });
    }

    /** A URL-safe slug that does not collide with an existing sale. */
    public static function uniqueSlug(string $title): string
    {
        $base = Str::slug($title) ?: 'herrac';
        $slug = $base;
        $n = 2;
        while (static::query()->where('slug', $slug)->exists()) {
            $slug = "{$base}-{$n}";
            $n++;
        }

        return $slug;
    }

    public function auctions(): HasMany
    {
        return $this->hasMany(Auction::class, 'event_id');
    }

    // ---- Clock ---------------------------------------------------------------

    /** Seconds until the sale opens; 0 once it has. */
    public function secondsUntilStart(): int
    {
        if ($this->starts_at === null || $this->starts_at->isPast()) {
            return 0;
        }

        return max(0, $this->starts_at->diffInSeconds(Carbon::now(), false) * -1);
    }

    /** Seconds until the first lot falls; 0 once the sale is over. */
    public function secondsUntilEnd(): int
    {
        if ($this->ends_at === null || $this->ends_at->isPast()) {
            return 0;
        }

        return max(0, $this->ends_at->diffInSeconds(Carbon::now(), false) * -1);
    }

    /**
     * When a given lot falls. Lots go in their numbered order, one interval
     * apart, so a bidder chasing two machines is not asked to be in two places
     * at the same second.
     */
    public function closeTimeForLot(int $lotNumber): ?Carbon
    {
        if ($this->ends_at === null) {
            return null;
        }

        return $this->ends_at->copy()->addSeconds(max(0, $lotNumber - 1) * (int) $this->lot_interval_seconds);
    }

    /** The next lot number in this sale. */
    public function nextLotNumber(): int
    {
        return (int) $this->auctions()->max('lot_number') + 1;
    }

    // ---- Scopes -------------------------------------------------------------

    public function scopePublic(Builder $q): Builder
    {
        return $q->where('status', '!=', AuctionEventStatus::Draft->value);
    }

    /** Sales still taking bids, soonest first. */
    public function scopeOpen(Builder $q): Builder
    {
        return $q->whereIn('status', [AuctionEventStatus::Scheduled->value, AuctionEventStatus::Live->value]);
    }
}
