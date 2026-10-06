<?php

namespace App\Models;

use App\Enums\ApprovalStatus;
use App\Enums\ListingSource;
use App\Enums\ListingStatus;
use App\Enums\ListingType;
use App\Enums\LotGrade;
use App\Enums\PriceUnit;
use App\Enums\SaleMode;
use App\Support\Cities;
use Database\Factories\ListingFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Listing extends Model
{
    /** @use HasFactory<ListingFactory> */
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'provider_id',
        'category_id',
        'type',
        'sale_mode',
        'lot_grade',
        'title',
        'description',
        'status',
        'price',
        'price_unit',
        'currency',
        'city',
        'current_lat',
        'current_lng',
        'service_radius_km',
        'quantity_available',
        'unit',
        'photo_url',
        'photos',
        'photos_original',
        'video_url',
        'attributes',
        'approval_status',
        'approved_at',
        'submitted_at',
        'approved_by',
        'created_by_admin_id',
        'auction_runs_allowed',
        'auction_runs_granted_by',
        'auction_runs_granted_at',
        'rejection_reason',
        'premium_until',
        'source',
        'external_id',
        'external_url',
        'external_store_name',
        'synced_at',
    ];

    protected static function booted(): void
    {
        static::saving(function (Listing $listing) {
            $listing->syncCityAndCoordinates();
        });
    }

    /**
     * Keep `city` and the map point consistent, so a seller only has to give
     * one of them.
     *
     * - Named a place (new, or changed) without placing a pin: a located
     *   listing (rental/service) goes on the map at the town centre. Goods
     *   stay unpinned on purpose, so a "nearby" search keeps showing them.
     * - Moved the pin without naming a place: the nearest place is inferred
     *   (kept as it was when the pin lands nowhere near one).
     */
    public function syncCityAndCoordinates(): void
    {
        $cityChanged = $this->isDirty('city');
        $hasCoords = $this->current_lat !== null && $this->current_lng !== null;
        // A new row is "dirty" in every attribute it was given, null included.
        $coordsChanged = $this->exists ? $this->isDirty(['current_lat', 'current_lng']) : $hasCoords;

        if ($this->city && $cityChanged && (! $coordsChanged || ! $hasCoords) && $this->type !== ListingType::Goods) {
            $city = Cities::find($this->city);
            if ($city !== null) {
                $this->current_lat = $city['lat'];
                $this->current_lng = $city['lng'];
            }
        } elseif ($hasCoords && ! $cityChanged && ($coordsChanged || ! $this->city)) {
            $this->city = Cities::nearest((float) $this->current_lat, (float) $this->current_lng) ?? $this->city;
        }
    }

    protected function casts(): array
    {
        return [
            'type' => ListingType::class,
            'sale_mode' => SaleMode::class,
            'lot_grade' => LotGrade::class,
            'status' => ListingStatus::class,
            'price_unit' => PriceUnit::class,
            'approval_status' => ApprovalStatus::class,
            'source' => ListingSource::class,
            'approved_at' => 'datetime',
            'submitted_at' => 'datetime',
            'auction_runs_granted_at' => 'datetime',
            'premium_until' => 'datetime',
            'synced_at' => 'datetime',
            'photos' => 'array',
            'photos_original' => 'array',
            'attributes' => 'array',
            'price' => 'decimal:2',
            'quantity_available' => 'decimal:2',
            'current_lat' => 'decimal:7',
            'current_lng' => 'decimal:7',
            'service_radius_km' => 'decimal:2',
            'rating_avg' => 'decimal:2',
        ];
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'provider_id')->withTrashed();
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by')->withTrashed();
    }

    /** Every auction run of this lot (a relisted lot has several). */
    public function auctions(): HasMany
    {
        return $this->hasMany(Auction::class);
    }

    /** The current (or most recent) auction run. */
    public function latestAuction(): HasOne
    {
        return $this->hasOne(Auction::class)->latestOfMany();
    }

    /** Sold to the highest bidder rather than at the listed price. */
    public function isAuction(): bool
    {
        return ($this->sale_mode ?? SaleMode::Fixed) === SaleMode::Auction;
    }

    /**
     * How many times this lot may go to auction in total. An admin's grant
     * wins; otherwise the house limit applies.
     */
    public function auctionRunsAllowed(): int
    {
        return (int) ($this->auction_runs_allowed ?? config('marketplace.auction.max_runs', 3));
    }

    /** Attempts still on the clock. Never negative, even after a grant is cut. */
    public function auctionRunsLeft(): int
    {
        return max(0, $this->auctionRunsAllowed() - (int) $this->auction_runs_used);
    }

    /** No attempts left: this lot cannot be put up again without a grant. */
    public function auctionRunsExhausted(): bool
    {
        return $this->auctionRunsLeft() === 0;
    }

    /** Ordinary priced listings, i.e. what the marketplace feed shows. */
    public function scopeFixedPrice(Builder $q): Builder
    {
        return $q->where('sale_mode', SaleMode::Fixed->value);
    }

    /** A paid promotion that hasn't lapsed yet. */
    public function isPremium(): bool
    {
        return $this->premium_until !== null && $this->premium_until->isFuture();
    }

    /**
     * Imported from a partner catalogue. These render as normal cards but are
     * referral-only: no booking, order, payment, review or premium may touch
     * them, and the importer owns their content.
     */
    public function isExternal(): bool
    {
        return ($this->source ?? ListingSource::Fermachi)->isExternal();
    }

    /** Our members' own listings. */
    public function scopeNative(Builder $q): Builder
    {
        return $q->where('source', ListingSource::Fermachi->value);
    }

    /** Imported partner listings. */
    public function scopeExternal(Builder $q): Builder
    {
        return $q->where('source', '!=', ListingSource::Fermachi->value);
    }

    public function scopeAvailable(Builder $q): Builder
    {
        return $q->where('status', ListingStatus::Available->value);
    }

    /** Publicly visible: approved by an admin. */
    public function scopeApproved(Builder $q): Builder
    {
        return $q->where('approval_status', ApprovalStatus::Approved->value);
    }

    public function scopeOfType(Builder $q, ListingType|string $type): Builder
    {
        return $q->where('type', $type instanceof ListingType ? $type->value : $type);
    }

    /**
     * The three shelves a shopper actually browses.
     *
     * `type` answers "how do I get it" (rent, hire, buy), which is not how
     * anyone shops: a tractor to rent is `rental` and the same tractor for sale
     * is `goods`, filed beside the fertiliser. So "Texnika" means machinery
     * whichever way it is offered, and "Ləvazimat" means the consumables that
     * are left once machinery is taken out of `goods`.
     */
    public function scopeInSegment(Builder $q, string $segment): Builder
    {
        $machinery = Category::query()->where('slug', 'machinery-sale')->value('id');
        $forSale = $machinery ? Category::subtreeIds($machinery) : [];

        return match ($segment) {
            'machinery' => $q->where(fn (Builder $w) => $w
                ->where('type', ListingType::Rental->value)
                ->orWhereIn('category_id', $forSale)),
            'services' => $q->where('type', ListingType::Service->value),
            'supplies' => $q->where('type', ListingType::Goods->value)
                ->whereNotIn('category_id', $forSale ?: [0]),
            default => $q,
        };
    }

    public function scopeOfCategory(Builder $q, int $categoryId): Builder
    {
        // Subtree-aware: filtering by "Gübrə" includes listings filed under
        // "Kaliumlu gübrələr › Kalium sulfat", or a parent category would read
        // as an empty shelf the moment sellers use the finer nodes.
        return $q->whereIn('category_id', Category::subtreeIds($categoryId));
    }

    /**
     * Approximate distance filter (haversine) – Postgres-friendly raw SQL.
     * Located listings within the radius PLUS listings without coordinates
     * (e.g. goods, which are rarely geo-tagged) so a "nearby" filter narrows the
     * map-able items without hiding the entire goods catalogue. Null distances
     * sort last (Postgres orders NULLs last on an ascending sort).
     */
    public function scopeWithinRadius(Builder $q, float $lat, float $lng, float $km): Builder
    {
        $expr = '6371 * acos(cos(radians(?)) * cos(radians(current_lat)) * cos(radians(current_lng) - radians(?)) + sin(radians(?)) * sin(radians(current_lat)))';

        return $q->selectRaw("listings.*, ($expr) AS distance_km", [$lat, $lng, $lat])
            ->where(function (Builder $sub) use ($expr, $lat, $lng, $km) {
                $sub->whereRaw("$expr <= ?", [$lat, $lng, $lat, $km])
                    ->orWhereNull('current_lat')
                    ->orWhereNull('current_lng');
            })
            ->orderBy('distance_km');
    }
}
