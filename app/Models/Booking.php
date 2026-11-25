<?php

namespace App\Models;

use App\Enums\BookingKind;
use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use Database\Factories\BookingFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class Booking extends Model
{
    /** @use HasFactory<BookingFactory> */
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'reference',
        'kind',
        'customer_id',
        'provider_id',
        'listing_id',
        'auction_id',
        // Tractor jobs (FLOWS.md "Traktor işi").
        'window_start',
        'window_end',
        'price_min_per_ha',
        'price_max_per_ha',
        'offered_price_per_ha',
        'accepted_offer_id',
        'equipment_id',
        'price_per_ha',
        'start_date',
        'end_date',
        'operator_id',
        'operator_rate_per_ha',
        'operator_assigned_at',
        'funding_due_at',
        'reminders',
        'proposed_start_date',
        'proposed_end_date',
        'dates_proposed_by',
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
        'location_boundary',
        'notes',
        'completion_notes',
        'cancellation_reason',
    ];

    protected function casts(): array
    {
        return [
            'kind' => BookingKind::class,
            'status' => BookingStatus::class,
            'window_start' => 'date',
            'window_end' => 'date',
            'start_date' => 'date',
            'end_date' => 'date',
            'proposed_start_date' => 'date',
            'proposed_end_date' => 'date',
            'price_min_per_ha' => 'decimal:2',
            'price_max_per_ha' => 'decimal:2',
            'offered_price_per_ha' => 'decimal:2',
            'location_boundary' => 'array',
            'price_per_ha' => 'decimal:2',
            'operator_rate_per_ha' => 'decimal:2',
            'operator_assigned_at' => 'datetime',
            'funding_due_at' => 'datetime',
            'reminders' => 'array',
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
            $kind = $booking->kind instanceof BookingKind ? $booking->kind : BookingKind::tryFrom((string) $booking->kind);
            $prefix = match ($kind) {
                BookingKind::Order => 'OR-',
                BookingKind::TractorJob => 'TJ-',
                default => 'BK-',
            };
            $booking->reference ??= $prefix.strtoupper(Str::random(10));
            $booking->requested_at ??= now();
        });
    }

    public function isOrder(): bool
    {
        return $this->kind === BookingKind::Order;
    }

    public function isTractorJob(): bool
    {
        return $this->kind === BookingKind::TractorJob;
    }

    /**
     * An open request: a customer asked for a category of work/goods without
     * picking a specific listing, and no provider has claimed it yet.
     */
    public function isOpen(): bool
    {
        return ! $this->isTractorJob()
            && $this->listing_id === null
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
    public function cancellationDeadline(): ?Carbon
    {
        // Tractor jobs: free until N days before the first work day (Baku).
        if ($this->isTractorJob()) {
            return $this->workStartsAt()?->subDays((int) config('marketplace.tractor.free_cancel_days', 7));
        }

        return $this->scheduled_for?->copy()
            ->subHours((int) config('marketplace.free_cancel_window_hours', 6));
    }

    /**
     * The earliest moment a job may be started: no more than
     * config(start_window_hours) before the scheduled start. Clients mirror
     * this to hide the start button (and explain why) until it opens. Null when
     * nothing is scheduled. Mirrors BookingPolicy::start.
     */
    public function startWindowOpensAt(): ?Carbon
    {
        // Tractor jobs start any time on their first work day.
        if ($this->isTractorJob()) {
            return $this->workStartsAt();
        }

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
        if ($this->isTractorJob()) {
            return (float) config('marketplace.tractor.commission_rate', 0.10);
        }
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
        // Tractor jobs split three ways: the operator's pay comes out of the
        // owner's side too (a late-cancel fee is the owner's alone).
        if ($this->isTractorJob() && $this->status !== BookingStatus::Cancelled) {
            $base = $this->chargeBase();

            return $base === null ? null : round($base - round($base * $this->commissionRate(), 2) - $this->operatorPay(), 2);
        }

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

    /** Owners' offers on a tractor job. */
    public function offers(): HasMany
    {
        return $this->hasMany(JobOffer::class);
    }

    public function operatorInvites(): HasMany
    {
        return $this->hasMany(OperatorInvite::class);
    }

    public function acceptedOffer(): BelongsTo
    {
        return $this->belongsTo(JobOffer::class, 'accepted_offer_id');
    }

    /** The tractor doing the job (an equipment row). */
    public function equipment(): BelongsTo
    {
        return $this->belongsTo(Equipment::class);
    }

    public function operator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'operator_id')->withTrashed();
    }

    /**
     * Where a tractor job stands, for clients to display (FLOWS.md "Traktor
     * işi"). Null for other kinds.
     */
    public function tractorStage(): ?string
    {
        if (! $this->isTractorJob()) {
            return null;
        }

        return match ($this->status) {
            BookingStatus::Pending => 'open',
            BookingStatus::Accepted => match (true) {
                $this->operator_id === null => 'needs_operator',
                // The farmer sent a bank transfer; an admin confirms it.
                $this->hasPendingBankTransfer() => 'awaiting_bank',
                default => 'awaiting_funding',
            },
            // Funded but the operator left: the owner must find another.
            BookingStatus::Scheduled => $this->operator_id === null ? 'needs_operator' : 'ready',
            BookingStatus::InProgress => $this->provider_done_at ? 'awaiting_confirmation' : 'in_progress',
            BookingStatus::Completed => 'completed',
            default => 'cancelled',
        };
    }

    /** Escrow funded (held or released) on a tractor job. */
    /** Midnight (Baku) of the first work day, as UTC. */
    public function workStartsAt(): ?Carbon
    {
        return $this->start_date
            ? Carbon::parse($this->start_date->toDateString(), 'Asia/Baku')->utc()
            : null;
    }

    /**
     * Hectares billed: what was actually worked, capped at what was paid for
     * (the estimate). Before completion, the estimate.
     */
    public function billedHectares(): float
    {
        $paid = (float) $this->estimated_hectares;

        return $this->actual_hectares !== null ? min((float) $this->actual_hectares, $paid) : $paid;
    }

    /** The operator's share: billed ha × their rate (0 when the owner drives or nobody's set). */
    public function operatorPay(): float
    {
        if (! $this->isTractorJob() || $this->operator_rate_per_ha === null || $this->status === BookingStatus::Cancelled) {
            return 0.0;
        }

        return round($this->billedHectares() * (float) $this->operator_rate_per_ha, 2);
    }

    /**
     * Whom $user can rate on a finished tractor job: the farmer rates the
     * owner and (if someone else drove) the operator; they each rate the
     * farmer. Each carries whether it's already done.
     *
     * @return array<int, array{id: int, name: string, role: string, direction: string, reviewed: bool}>
     */
    public function reviewTargetsFor(User $user): array
    {
        $this->loadMissing(['customer', 'provider', 'operator', 'reviews']);
        $targets = [];
        $add = function (?User $u, string $role, string $direction) use (&$targets, $user) {
            if ($u && $u->id !== $user->id && ! collect($targets)->contains('id', $u->id)) {
                $targets[] = [
                    'id' => $u->id,
                    'name' => $u->name,
                    'role' => $role,
                    'direction' => $direction,
                    'reviewed' => $this->reviews->contains(fn ($r) => $r->reviewer_id === $user->id && $r->reviewee_id === $u->id),
                ];
            }
        };
        if ($user->id === $this->customer_id) {
            $add($this->provider, 'owner', 'customer_to_provider');
            $add($this->operator, 'operator', 'customer_to_operator');
        } elseif (in_array($user->id, [$this->provider_id, $this->operator_id], true)) {
            $add($this->customer, 'farmer', $user->id === $this->provider_id ? 'provider_to_customer' : 'operator_to_customer');
        }

        return $targets;
    }

    /** A bank transfer the farmer declared that an admin hasn't confirmed. */
    public function hasPendingBankTransfer(): bool
    {
        return $this->relationLoaded('payments')
            ? $this->payments->contains(fn (Payment $p) => $p->isPendingBankTransfer())
            : $this->payments()->where('provider', Payment::PROVIDER_BANK)->where('status', PaymentStatus::Pending->value)->exists();
    }

    public function isFundedTractorJob(): bool
    {
        return $this->payments()->whereIn('status', ['held', 'completed'])->exists();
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
                ->orWhere('provider_id', $user->id)
                ->orWhere('operator_id', $user->id);
        });
    }

    /**
     * Pending open requests not yet tied to a listing or provider. Tractor
     * jobs are never open requests: they take offers instead of a claim.
     */
    /** Not placed or served by a test account (admin counts and exports). */
    public function scopeReal(Builder $q): Builder
    {
        return $q->whereNotIn($q->qualifyColumn('customer_id'), User::testIds())
            ->where(fn ($w) => $w->whereNull($q->qualifyColumn('provider_id'))->orWhereNotIn($q->qualifyColumn('provider_id'), User::testIds()));
    }

    public function scopeOpen(Builder $q): Builder
    {
        return $q->where('kind', '!=', BookingKind::TractorJob->value)
            ->whereNull('listing_id')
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
