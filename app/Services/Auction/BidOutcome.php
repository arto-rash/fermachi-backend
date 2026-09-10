<?php

namespace App\Services\Auction;

use App\Models\Auction;
use App\Models\Bid;

/**
 * What placing a bid did. `reason` is one of:
 *  - leading   : the bidder now leads
 *  - raised    : the bidder already led and only lifted their ceiling
 *  - outbid    : the leader's proxy answered above the bidder's max
 *  - tie_lost  : the bidder matched the leader's max; the earlier max keeps the lead
 */
final class BidOutcome
{
    public function __construct(
        public readonly Auction $auction,
        public readonly bool $amLeading,
        public readonly string $reason,
        public readonly ?int $previousLeaderId,
        public readonly bool $extended,
        public readonly ?Bid $lastBid,
    ) {}
}
