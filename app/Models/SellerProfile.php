<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * The business identity behind a selling member (təchizatçı). See the
 * create_seller_profiles migration for scope; this is the minimal registration
 * set, not the full compliance record.
 */
class SellerProfile extends Model
{
    protected $fillable = [
        'user_id',
        'business_name',
        'voen',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /** Top-level Goods categories this supplier sells in. */
    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class, 'category_seller_profile');
    }
}
