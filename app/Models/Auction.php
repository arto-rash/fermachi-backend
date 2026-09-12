<?php

namespace App\Models;

use App\Enums\AuctionStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * One run of a lot in a timed auction (Hərrac). The listing carries the
 * content (title, photos, category, quantity); this row carries the clock,
 * the price, and who is winning. Money and bid math live in
 * App\Services\Auction\AuctionEngine; this model only answers questions.
 */
class Auction extends Model
{
    /** @use HasFactory<\Database\Factories\AuctionFactory> */
    use HasFactory;

    protected $fillable = [
        'listing_id',
        'seller_id',
        'event_id',
        'lot_number',
        'run_no',
        'status',
        'starting_price',
        'reserve_price',
        'buy_now_price',
        'current_price',
        'bid_count',
        'bidder_count',
        'leading_bidder_id',
        'winner_id',
        'hammer_price',
        'duration_days',
        'scheduled_start_at',
        'starts_at',
        'ends_at',
        'original_ends_at',
        'extension_count',
        'closed_at',
        'bought_now_at',
        'reserve_decision_due_at',
        'payment_due_at',
        'ending_soon_notified_at',
        'payment_reminder_sent_at',
        'cancelled_at',
        'cancellation_reason',
    ];

    protected function casts(): array
    {
        return [
            'status' => AuctionStatus::class,
            'starting_price' => 'decimal:2',
            'reserve_price' => 'decimal:2',
            'buy_now_price' => 'decimal:2',
            'current_price' => 'decimal:2',
            'hammer_price' => 'decimal:2',
            'scheduled_start_at' => 'datetime',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'original_ends_at' => 'datetime',
            'closed_at' => 'datetime',
            'bought_now_at' => 'datetime',
            'reserve_decision_due_at' => 'datetime',
            'payment_due_at' => 'datetime',
            'ending_soon_notified_at' => 'datetime',
            'payment_reminder_sent_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    // ---- Relations ----------------------------------------------------------

    public function listing(): BelongsTo
    {
        return $this->belongsTo(Listing::class)->withTrashed();
    }

    /** The sale this lot belongs to, when it is part of one. */
    public function event(): BelongsTo
    {
        return $this->belongsTo(AuctionEvent::class, 'event_id');
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'seller_id')->withTrashed();
    }

    public function leadingBidder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'leading_bidder_id')->withTrashed();
    }

    public function winner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'winner_id')->withTrashed();
    }

    /** Hidden per-bidder ceilings + alias numbers. */
    public function bidders(): HasMany
    {
        return $this->hasMany(AuctionBidder::class);
    }

    /** Public history, oldest first (order by id, not created_at: rows in one transaction share a timestamp). */
    public function bids(): HasMany
    {
        return $this->hasMany(Bid::class)->orderBy('id');
    }

    public function watchers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'auction_watchers')->withPivot('created_at');
    }

    /** The goods order created when the lot sold. */
    public function order(): HasOne
    {
        return $this->hasOne(Booking::class, 'auction_id');
    }

    // ---- Price maths --------------------------------------------------------

    /**
     * The bid increment at a given price, from the config table
     * ([lower bound, increment] rows; the last row whose bound <= price wins).
     */
    public static function incrementFor(float $price): int
    {
        $increment = 5;
        foreach ((array) config('marketplace.auction.increments', []) as [$from, $step]) {
            if ($price >= $from) {
                $increment = (int) $step;
            }
        }

        return $increment;
    }

    /** The increment that applies right now. */
    public function bidIncrement(): int
    {
        return self::incrementFor((float) ($this->current_price ?? $this->starting_price));
    }

    /** The lowest max a newcomer may enter: the start price, else one step up. */
    public function minNextBid(): int
    {
        if ($this->current_price === null) {
            return (int) $this->starting_price;
        }

        return (int) $this->current_price + $this->bidIncrement();
    }

    /**
     * Whether the lot can still be taken outright. Buy Now is the way past a
     * two-month wait, so it stands only while the lot is untouched: once
     * somebody bids, the price belongs to the room.
     */
    public function canBuyNow(): bool
    {
        return $this->buy_now_price !== null
            && $this->bid_count === 0
            && $this->status === AuctionStatus::Live
            && $this->ends_at !== null
            && $this->ends_at->isFuture();
    }

    public function hasReserve(): bool
    {
        return $this->reserve_price !== null;
    }

    /** True when there is no reserve, or the current price has reached it. */
    public function reserveMet(): bool
    {
        if ($this->reserve_price === null) {
            return true;
        }

        return $this->current_price !== null && (float) $this->current_price >= (float) $this->reserve_price;
    }

    // ---- Clock ---------------------------------------------------------------

    public function isLive(): bool
    {
        return $this->status === AuctionStatus::Live
            && $this->ends_at !== null
            && $this->ends_at->isFuture();
    }

    /** Seconds until the close, never negative; 0 when not live. */
    public function secondsLeft(): int
    {
        if ($this->status !== AuctionStatus::Live || $this->ends_at === null) {
            return 0;
        }

        return max(0, $this->ends_at->diffInSeconds(Carbon::now(), false) * -1);
    }

    public function isExtended(): bool
    {
        return $this->extension_count > 0;
    }

    // ---- Viewer helpers ------------------------------------------------------

    public function bidderFor(?User $user): ?AuctionBidder
    {
        if ($user === null) {
            return null;
        }

        if ($this->relationLoaded('bidders')) {
            return $this->bidders->firstWhere('user_id', $user->id);
        }

        return $this->bidders()->where('user_id', $user->id)->first();
    }

    public function aliasFor(?User $user): ?int
    {
        return $this->bidderFor($user)?->alias_no;
    }

    public function aliasOf(?int $userId): ?int
    {
        if ($userId === null) {
            return null;
        }

        if ($this->relationLoaded('bidders')) {
            return $this->bidders->firstWhere('user_id', $userId)?->alias_no;
        }

        return $this->bidders()->where('user_id', $userId)->value('alias_no');
    }

    public function isSeller(?User $user): bool
    {
        return $user !== null && $user->id === $this->seller_id;
    }

    // ---- Scopes -------------------------------------------------------------

    /** Everything a visitor may see (drafts await moderation). */
    public function scopePublic(Builder $q): Builder
    {
        return $q->where('status', '!=', AuctionStatus::Draft->value);
    }

    public function scopeLive(Builder $q): Builder
    {
        return $q->where('status', AuctionStatus::Live->value);
    }

    public function scopeEnded(Builder $q): Builder
    {
        return $q->whereIn('status', [
            AuctionStatus::Sold->value,
            AuctionStatus::ReserveNotMet->value,
            AuctionStatus::Unsold->value,
            AuctionStatus::Cancelled->value,
            AuctionStatus::Unpaid->value,
        ]);
    }
}
