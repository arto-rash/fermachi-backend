<?php

namespace App\Models;

use Database\Factories\EquipmentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A machine a user owns. Its `category` is the equipment TYPE (a `rental`
 * category such as tractor/drone), or null for a free-text "Other" type.
 * `functions` are the `service` categories it can perform (plowing, spraying…).
 */
class Equipment extends Model
{
    /** @use HasFactory<EquipmentFactory> */
    use HasFactory;

    // "equipment" is uncountable – pin the table so it never pluralises oddly.
    protected $table = 'equipment';

    // GPS telematics isn't wired yet, so a new machine tracks as "coming soon".
    protected $attributes = [
        'tracking_status' => 'coming_soon',
    ];

    protected $fillable = [
        'user_id',
        'category_id',
        'type_other',
        'name',
        'serial_number',
        'tracking_status',
        'last_lat',
        'last_lng',
        'last_location_at',
        'is_active',
        'notes',
        'make',
        'model',
        'year',
        'horsepower',
        'plate_number',
        'photos',
        'base_lat',
        'base_lng',
        'service_radius_km',
        'ha_per_day',
    ];

    protected function casts(): array
    {
        return [
            'last_lat' => 'decimal:7',
            'last_lng' => 'decimal:7',
            'last_location_at' => 'datetime',
            'is_active' => 'boolean',
            'photos' => 'array',
            'base_lat' => 'decimal:7',
            'base_lng' => 'decimal:7',
            'ha_per_day' => 'decimal:2',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /** The equipment type, as a rental category (null for "Other"). */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /** Service categories this machine can perform. */
    public function functions(): BelongsToMany
    {
        return $this->belongsToMany(Category::class, 'equipment_function', 'equipment_id', 'category_id')
            // A tractor's own rate and pace for each work it does.
            ->withPivot(['price_per_ha', 'ha_per_day']);
    }

    public function scopeActive(Builder $q): Builder
    {
        return $q->where('is_active', true);
    }
}
