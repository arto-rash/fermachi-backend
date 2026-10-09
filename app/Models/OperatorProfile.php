<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A tractor operator's working profile: what they drive, how far they travel,
 * whether they're taking work. Operators are free agents; owners invite them
 * to jobs (see FLOWS.md "Traktor işi").
 */
class OperatorProfile extends Model
{
    protected $fillable = [
        'user_id', 'experience_years', 'licence_number', 'licence_photo_url', 'licence_document_path', 'bio',
        'home_lat', 'home_lng', 'radius_km', 'is_available', 'min_rate_per_ha',
    ];

    protected function casts(): array
    {
        return [
            'home_lat' => 'decimal:7',
            'home_lng' => 'decimal:7',
            'is_available' => 'boolean',
            'min_rate_per_ha' => 'decimal:2',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /** Machine types (rental categories: tractor, harvester…) this operator drives. */
    public function machineTypes(): BelongsToMany
    {
        return $this->belongsToMany(Category::class, 'operator_machine_types', 'operator_profile_id', 'category_id');
    }
}
