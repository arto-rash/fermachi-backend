<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A bidder's hidden ceiling in one auction plus their anonymous alias
 * ("Təklifçi 3"). Raise-only: the engine never lowers max_amount.
 */
class AuctionBidder extends Model
{
    protected $fillable = ['auction_id', 'user_id', 'alias_no', 'max_amount', 'max_set_at'];

    protected function casts(): array
    {
        return [
            'max_amount' => 'decimal:2',
            'max_set_at' => 'datetime',
        ];
    }

    public function auction(): BelongsTo
    {
        return $this->belongsTo(Auction::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }
}
