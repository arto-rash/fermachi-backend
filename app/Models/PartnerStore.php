<?php

namespace App\Models;

use App\Enums\ListingSource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A seller behind imported listings, with the contact details a buyer needs to
 * reach them directly.
 *
 * These details are deliberately NOT part of ListingResource. They are served
 * only by the reveal endpoint, so a phone number never sits in a page payload
 * where a crawler would find it.
 */
class PartnerStore extends Model
{
    protected $fillable = [
        'source',
        'external_id',
        'name',
        'phones',
        'email',
        'website',
        'address',
        'delivery_cities',
        'logo_url',
        'synced_at',
        'consent_basis',
        'consent_recorded_at',
        'contact_expires_at',
    ];

    protected function casts(): array
    {
        return [
            'source' => ListingSource::class,
            'phones' => 'array',
            'delivery_cities' => 'array',
            'synced_at' => 'datetime',
            'consent_recorded_at' => 'datetime',
            'contact_expires_at' => 'datetime',
        ];
    }

    public function listings(): HasMany
    {
        return $this->hasMany(Listing::class, 'external_store_id', 'external_id')
            ->where('listings.source', $this->source?->value ?? ListingSource::Tapagro->value);
    }

    /** Whether there is anything worth revealing. */
    public function hasContact(): bool
    {
        return ! empty($this->phones) || filled($this->email) || filled($this->website);
    }
}
