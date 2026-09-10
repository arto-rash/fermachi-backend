<?php

namespace App\Models;

use App\Enums\BookingKind;
use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Booking extends Model
{
    /** @use HasFactory<\Database\Factories\BookingFactory> */
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'reference',
        'kind',
        'customer_id',
        'provider_id',
        'listing_id',
        'auction_id',
        'category_id',
        'farm_id',
        'status',
        'requested_at',
        'scheduled_for',
        'proposed_scheduled_for',
        'started_at',
        'completed_at',
        'provider_done_at',
        'customer_done_at',
        'cancelled_at',
        'estimated_hectares',
        'actual_hectares',
        'estimated_hours',
        'actual_hours',
        'quantity',
        'unit_price',
        'quoted_price',
        'agreed_price',
        'price_proposed_by',
        'price_agreed_at',
        'final_price',
        'cancellation_fee',
        'delivery_method',
        'delivery_fee',
        'currency',
        'location_lat',
        'location_lng',
        'location_address',
        'notes',
        'completion_notes',
        'cancellation_reason',
    ];

    protected function casts(): array
    {
        return [
            'kind' => BookingKind::class,
            'status' => BookingStatus::class,
            'requested_at' => 'datetime',
            'scheduled_for' => 'datetime',
            'proposed_scheduled_for' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'provider_done_at' => 'datetime',
            'customer_done_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'estimated_hectares' => 'decimal:2',
            'actual_hectares' => 'decimal:2',
            'quantity' => 'decimal:2',
            'unit_price' => 'decimal:2',
            'quoted_price' => 'decimal:2',
            'agreed_price' => 'decimal:2',
            'price_agreed_at' => 'datetime',
            'final_price' => 'decimal:2',
            'cancellation_fee' => 'decimal:2',
            'delivery_fee' => 'decimal:2',
            'location_lat' => 'decimal:7',
            'location_lng' => 'decimal:7',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $booking) {
            $prefix = ($booking->kind === BookingKind::Order || $booking->kind === BookingKind::Order->value)
                ? 'OR-'
                : 'BK-';
            $booking->reference ??= $prefix.strtoupper(Str::random(10));
            $booking->requested_at ??= now();
        });
    }

    public function isOrder(): bool
    {
        return $this->kind === BookingKind::Order;
    }

    /**
     * An open request: a customer asked for a category of work/goods without
     * picking a specific listing, and no provider has claimed it yet.
     */
    public function isOpen(): bool
    {
        return $this->listing_id === null
            && $this->provider_id === null
            && $this->status === BookingStatus::Pending;
    }

    public function hasAgreedPrice(): bool
    {
        return $this->agreed_price !== null;
    }

    /** The escrow payment for this booking (held in escrow or already released). */
    public function escrowPayment(): ?Payment
    {
        return $this->payments->first(fn (Payment $p) => in_array(
            $p->status,
            [PaymentStatus::Held, PaymentStatus::Completed],
            true,
        ));
    }

    /** The buyer has funded escrow (money is held or already released). */
    public function isFunded(): bool
    {
        return $this->escrowPayment() !== null;
    }

    /** Both sides have confirmed the job is done. */
    public function bothConfirmedDone(): bool
    {
        return $this->provider_done_at !== null && $this->customer_done_at !== null;
    }

    /**
     * A still-pending booking whose scheduled time already passed: nobody took
     * the job in time, so it can no longer be accepted or claimed.
     */
    public function isExpired(): bool
    {
        return $this->status === BookingStatus::Pending
            && $this->scheduled_for !== null
            && $this->scheduled_for->isPast();
    }

    /**
     * Customers may cancel an accepted job for FREE up to this moment
     * (config: free_cancel_window_hours before the scheduled start). Later
     * cancellations are still possible but incur the late-cancellation fee.
     * Null when nothing is scheduled.
     */
    public function cancellationDeadline(): ?\Illuminate\Support\Carbon
    {
        return $this->scheduled_for?->copy()
            ->subHours((int) config('marketplace.free_cancel_window_hours', 6));
    }

    /**
     * The earliest moment a job may be started: no more than
     * config(start_window_hours) before the scheduled start. Clients mirror
     * this to hide the start button (and explain why) until it opens. Null when
     * nothing is scheduled. Mirrors BookingPolicy::start.
     */
    public function startWindowOpensAt(): ?\Illuminate\Support\Carbon
    {
        return $this->scheduled_for?->copy()
            ->subHours((int) config('marketplace.start_window_hours', 2));
    }

    /**
     * The transaction value commission is calculated on: the agreed/billed
     * price plus the delivery fee when the seller delivers. Null when nothing
     * is agreed yet. Cancellation penalty fees are handled separately and are
     * NOT part of the commission base.
     */
    public function chargeBase(): ?float
    {
        $base = $this->final_price ?? $this->agreed_price;
        if ($base === null) {
            return null;
        }

        $delivery = $this->delivery_method === 'seller_delivery' && $this->delivery_fee !== null
            ? (float) $this->delivery_fee
            : 0.0;

        return round((float) $base + $delivery, 2);
    }

    /** Settled from a won auction (the hammer price is the agreed price). */
    public function isAuctionOrder(): bool
    {
        return $this->auction_id !== null;
    }

    /**
     * Commission deducted from the provider's payout (0.20 = 20%). Orders that
     * come out of an auction carry the auction rate instead.
     */
    public function commissionRate(): float
    {
        if ($this->isAuctionOrder()) {
            return (float) config('marketplace.auction.commission_rate', 0.05);
        }

        return (float) config('marketplace.commission_rate', 0.20);
    }

    /** Commission added on top of what the buyer pays as a service fee (0 = none today). */
    public function buyerCommissionRate(): float
    {
        return (float) config('marketplace.buyer_commission_rate', 0.0);
    }

    /**
     * What the customer owes right now: the late-cancellation fee for a
     * cancelled booking (charged at face value, no buyer fee on a penalty),
     * otherwise the transaction value plus the buyer's commission. Null when
     * nothing is owed (yet).
     */
    public function totalDue(): ?float
    {
        if ($this->status === BookingStatus::Cancelled) {
            return $this->cancellation_fee !== null ? round((float) $this->cancellation_fee, 2) : null;
        }

        $base = $this->chargeBase();
        if ($base === null) {
            return null;
        }

        return round($base * (1 + $this->buyerCommissionRate()), 2);
    }

    /** The buyer's commission portion of total_due (0 on cancellation fees). */
    public function buyerFee(): ?float
    {
        if ($this->status === BookingStatus::Cancelled) {
            return $this->cancellation_fee !== null ? 0.0 : null;
        }

        $base = $this->chargeBase();

        return $base === null ? null : round($base * $this->buyerCommissionRate(), 2);
    }

    /**
     * What the provider nets after the seller-side commission, based on the
     * transaction value (or the cancellation fee). Null when nothing is due.
     */
    public function providerNet(): ?float
    {
        if ($this->status === BookingStatus::Cancelled) {
            return $this->cancellation_fee !== null
                ? round((float) $this->cancellation_fee * (1 - $this->commissionRate()), 2)
                : null;
        }

        $base = $this->chargeBase();

        return $base === null ? null : round($base * (1 - $this->commissionRate()), 2);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_id')->withTrashed();
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'provider_id')->withTrashed();
    }

    public function farm(): BelongsTo
    {
        return $this->belongsTo(Farm::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function listing(): BelongsTo
    {
        return $this->belongsTo(Listing::class);
    }

    /** The auction this order settles, when it came from one. */
    public function auction(): BelongsTo
    {
        return $this->belongsTo(Auction::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }

    public function conversation(): BelongsTo
    {
        // Per user-pair conversation this booking is attached to (bookings.conversation_id).
        return $this->belongsTo(Conversation::class);
    }

    public function scopeForUser(Builder $q, User $user): Builder
    {
        return $q->where(function (Builder $sub) use ($user) {
            $sub->where('customer_id', $user->id)
                ->orWhere('provider_id', $user->id);
        });
    }

    /** Pending open requests not yet tied to a listing or provider. */
    public function scopeOpen(Builder $q): Builder
    {
        return $q->whereNull('listing_id')
            ->whereNull('provider_id')
            ->where('status', BookingStatus::Pending->value);
    }

    /**
     * Haversine filter on the booking's job/delivery location. Rows without
     * coordinates are excluded; results are ordered nearest-first.
     */
    public function scopeWithinLocation(Builder $q, float $lat, float $lng, float $km): Builder
    {
        $expr = '6371 * acos(cos(radians(?)) * cos(radians(location_lat)) * cos(radians(location_lng) - radians(?)) + sin(radians(?)) * sin(radians(location_lat)))';

        return $q->whereNotNull('location_lat')
            ->whereNotNull('location_lng')
            ->whereRaw("$expr <= ?", [$lat, $lng, $lat, $km])
            ->selectRaw("bookings.*, $expr AS distance_km", [$lat, $lng, $lat])
            ->orderBy('distance_km');
    }
}
