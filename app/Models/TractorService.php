<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Reference economics for one tractor work (a service category): what a
 * hectare usually costs the farmer, burns in fuel and pays the operator.
 * Shown as guidance; owners set their own rates per tractor.
 */
class TractorService extends Model
{
    protected $fillable = [
        'category_id', 'reference_price_per_ha', 'fuel_l_per_ha', 'operator_rate_per_ha', 'icon', 'image_url', 'season_months', 'sort_order', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'reference_price_per_ha' => 'decimal:2',
            'fuel_l_per_ha' => 'decimal:2',
            'operator_rate_per_ha' => 'decimal:2',
            'is_active' => 'boolean',
            'season_months' => 'array',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function scopeActive(Builder $q): Builder
    {
        return $q->where('is_active', true);
    }

    /** Fuel price per litre (AZN), admin-editable. */
    public static function fuelPrice(): float
    {
        return (float) Setting::getValue('tractor.fuel_price_per_l', 1.0);
    }
}
