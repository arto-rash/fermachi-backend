<?php

namespace App\Models;

use App\Enums\ApprovalState;
use App\Enums\ListingType;
use App\Enums\UserRole;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

/**
 * A member is a phone number and a password. The number is confirmed by SMS at
 * registration; the email is an optional contact detail they may never fill in,
 * which is why this no longer implements MustVerifyEmail.
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasRoles, Notifiable, SoftDeletes;

    protected $fillable = [
        'name',
        'email',
        'phone',
        'phone_verified_at',
        'sima_verified_at',
        'sima_ref',
        'sima_name',
        'password',
        'avatar_url',
        'locale',
        'country',
        'region',
        'home_lat',
        'home_lng',
        'is_active',
        'is_farmer',
        'is_seller',
        'is_tractor_owner',
        'is_operator',
        'terms_accepted_at',
        'ai_premium_until',
        'ai_trial_started_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'sima_verified_at' => 'datetime',
            'terms_accepted_at' => 'datetime',
            'password' => 'hashed',
            'home_lat' => 'decimal:7',
            'home_lng' => 'decimal:7',
            'is_active' => 'boolean',
            'is_farmer' => 'boolean',
            'is_seller' => 'boolean',
            'is_tractor_owner' => 'boolean',
            'is_operator' => 'boolean',
            'owner_status' => ApprovalState::class,
            'operator_status' => ApprovalState::class,
            'owner_reviewed_at' => 'datetime',
            'operator_reviewed_at' => 'datetime',
            'suspended_at' => 'datetime',
            'rating_avg' => 'decimal:2',
            'ai_premium_until' => 'datetime',
            'ai_trial_started_at' => 'datetime',
            'is_test' => 'boolean',
        ];
    }

    /** FermachiAI messages the member has sent today (the anti-abuse cap). */
    public function aiMessagesToday(): int
    {
        return AiMessage::where('role', 'user')
            ->where('ai_messages.created_at', '>=', now()->startOfDay())
            ->whereHas('conversation', fn ($q) => $q->where('user_id', $this->id))
            ->count();
    }

    /**
     * Identity proven with SIMA, Azerbaijan's mobile e-signature. Required to
     * bid: a bid is a binding commitment, so the auction section wants a
     * legally recognised person behind it, not just a confirmed phone.
     */
    public function hasSimaIdentity(): bool
    {
        return $this->sima_verified_at !== null;
    }

    public function farms(): HasMany
    {
        return $this->hasMany(Farm::class);
    }

    public function listings(): HasMany
    {
        return $this->hasMany(Listing::class, 'provider_id');
    }

    /** The supplier (təchizatçı) business identity, if the member is a seller. */
    public function sellerProfile(): HasOne
    {
        return $this->hasOne(SellerProfile::class);
    }

    public function operatorProfile(): HasOne
    {
        return $this->hasOne(OperatorProfile::class);
    }

    /** A tractor owner's identity (company or person) and whether they drive. */
    public function ownerProfile(): HasOne
    {
        return $this->hasOne(OwnerProfile::class);
    }

    /** Tractors a company assigned me to drive (equipment_operators). */
    public function assignedEquipment(): BelongsToMany
    {
        return $this->belongsToMany(Equipment::class, 'equipment_operators', 'operator_id', 'equipment_id')->withTimestamps();
    }

    /**
     * An approved tractor owner registered as a company: may assign drivers
     * to its tractors (FLOWS.md "Traktor işi" → Şirkət operatorları).
     */
    public function isCompanyOwner(): bool
    {
        return $this->is_tractor_owner
            && $this->owner_status === ApprovalState::Approved
            && $this->ownerProfile?->kind === OwnerProfile::COMPANY;
    }

    /** The name a company goes by: its business name, else the account's. */
    public function companyName(): string
    {
        return (string) ($this->ownerProfile?->business_name ?: $this->name);
    }

    /**
     * Owner and driver are one account type in the app (21 Oct 2026): either
     * sign-up choice gets the tractor side. The choice itself stays as data.
     */
    public function isTractorSide(): bool
    {
        return $this->is_tractor_owner || $this->is_operator;
    }

    /**
     * The tractor side, approved by an admin on either form (owner or
     * driver): may add tractors and take jobs.
     */
    public function isApprovedOwner(): bool
    {
        return $this->isTractorSide()
            && ($this->owner_status === ApprovalState::Approved || $this->operator_status === ApprovalState::Approved);
    }

    /** An Operator an admin has approved: may accept invites and drive jobs. */
    public function isApprovedOperator(): bool
    {
        return $this->is_operator && $this->operator_status === ApprovalState::Approved;
    }

    /**
     * Whether the member may publish a Goods listing. A VÖEN is the minimum
     * business identity a sale needs (escrow pays a real, taxable entity), so it
     * gates the first sale even though it is optional at signup.
     */
    public function canSellGoods(): bool
    {
        return filled($this->sellerProfile?->voen);
    }

    public function ordersAsCustomer(): HasMany
    {
        return $this->hasMany(Booking::class, 'customer_id');
    }

    public function bookingsAsProvider(): HasMany
    {
        return $this->hasMany(Booking::class, 'provider_id');
    }

    public function reviewsReceived(): HasMany
    {
        return $this->hasMany(Review::class, 'reviewee_id');
    }

    public function reviewsGiven(): HasMany
    {
        return $this->hasMany(Review::class, 'reviewer_id');
    }

    public function deviceTokens(): HasMany
    {
        return $this->hasMany(DeviceToken::class);
    }

    /** Lots this member has bid on (their hidden ceilings live on the pivot rows). */
    public function auctionBids(): HasMany
    {
        return $this->hasMany(AuctionBidder::class);
    }

    public function aiSubscription(): HasOne
    {
        return $this->hasOne(AiSubscription::class);
    }

    public function aiConversations(): HasMany
    {
        return $this->hasMany(AiConversation::class);
    }

    /** The machinery this user owns. */
    public function equipment(): HasMany
    {
        return $this->hasMany(Equipment::class);
    }

    /**
     * Whether this user owns active equipment able to take on a job in the
     * given category. Equipment-type (rental) categories match the equipment's
     * own type; service categories match equipment that lists the service as
     * one of its functions.
     */
    public function hasEquipmentForCategory(Category $category): bool
    {
        return $this->equipment()
            ->active()
            ->approved()
            ->where(function ($q) use ($category) {
                if ($category->type === ListingType::Service) {
                    // A machine that ploughs (the root) also does şum (a child),
                    // and one listing şum covers a plowing request.
                    $ids = array_values(array_unique([...Category::ancestorIds($category->id), ...Category::subtreeIds($category->id)]));
                    $q->whereHas('functions', fn ($f) => $f->whereIn('categories.id', $ids));
                } else {
                    $q->where('category_id', $category->id);
                }
            })
            ->exists();
    }

    /**
     * Whether this user may take on a job in the given category. Goods orders
     * need no equipment. Otherwise they must own matching equipment OR already
     * list that category – you can't list a tractor you don't have, so existing
     * providers keep working without re-registering their gear.
     */
    public function canServeCategory(Category $category): bool
    {
        if ($category->type === ListingType::Goods) {
            return true;
        }

        if ($this->hasEquipmentForCategory($category)) {
            return true;
        }

        return $this->listings()->where('category_id', $category->id)->exists();
    }

    public function isAdmin(): bool
    {
        return $this->hasRole(UserRole::Admin->value);
    }

    /**
     * Whether the member has proven their phone number by SMS. True for anyone
     * who registered under the phone-first flow (the code is answered before the
     * account is created) and for legacy accounts that already had a number on
     * file. Gates the money actions – see EnsurePhoneIsVerified.
     */
    public function hasVerifiedPhone(): bool
    {
        return $this->phone_verified_at !== null;
    }

    /** Real members: not a staff or test account (admin counts and exports). */
    public function scopeReal(\Illuminate\Database\Eloquent\Builder $q): \Illuminate\Database\Eloquent\Builder
    {
        return $q->where($q->qualifyColumn('is_test'), false);
    }

    /** Ids of the test accounts, as a subquery. */
    public static function testIds(): \Illuminate\Database\Eloquent\Builder
    {
        return static::query()->withTrashed()->select('id')->where('is_test', true);
    }
}
