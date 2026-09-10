<?php

namespace App\Models;

use App\Enums\BidKind;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row of an auction's public history. Immutable once written; the amount
 * is the price the auction stood at after this row, and the bidder is shown
 * only as an alias number.
 */
class Bid extends Model
{
    /** @use HasFactory<\Database\Factories\BidFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = ['auction_id', 'bidder_id', 'alias_no', 'amount', 'max_amount', 'kind', 'created_at'];

    protected function casts(): array
    {
        return [
            'kind' => BidKind::class,
            'amount' => 'decimal:2',
            'max_amount' => 'decimal:2',
            'created_at' => 'datetime',
        ];
    }

    public function auction(): BelongsTo
    {
        return $this->belongsTo(Auction::class);
    }

    public function bidder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'bidder_id')->withTrashed();
    }
}
