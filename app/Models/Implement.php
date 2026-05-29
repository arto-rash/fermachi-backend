<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Implement extends Model
{
    /** @use HasFactory<\Database\Factories\ImplementFactory> */
    use HasFactory;

    protected $table = 'implements';

    protected $fillable = [
        'name',
        'slug',
        'category',
        'description',
        'icon',
    ];

    public function tractors(): BelongsToMany
    {
        return $this->belongsToMany(Tractor::class, 'implement_tractor')
            ->withPivot(['is_owned', 'notes'])
            ->withTimestamps();
    }
}
