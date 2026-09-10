<?php

namespace App\Events;

use App\Models\Auction;
use App\Models\Bid;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A bid landed: everyone looking at the lot sees the new price, count and
 * close time without polling. Public channel, so guests on the web page get
 * it too; the payload never carries a bidder identity, only the alias.
 */
class BidPlaced implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public $queue = 'broadcasts';

    public function __construct(public Auction $auction, public Bid $bid, public bool $extended = false) {}

    /** @return array<int, Channel> */
    public function broadcastOn(): array
    {
        return [new Channel('auction.'.$this->auction->id)];
    }

    public function broadcastAs(): string
    {
        return 'bid.placed';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        $a = $this->auction;

        return [
            'auction_id' => $a->id,
            'status' => $a->status?->value,
            'current_price' => $a->current_price !== null ? (float) $a->current_price : null,
            'min_next_bid' => $a->minNextBid(),
            'increment' => $a->bidIncrement(),
            'bid_count' => $a->bid_count,
            'bidder_count' => $a->bidder_count,
            'ends_at' => $a->ends_at?->toIso8601String(),
            'extension_count' => $a->extension_count,
            'extended' => $this->extended,
            'reserve_met' => $a->hasReserve() ? $a->reserveMet() : null,
            'leading_alias_no' => $a->aliasOf($a->leading_bidder_id),
            'server_time' => now()->toIso8601String(),
            'last_bid' => [
                'id' => $this->bid->id,
                'alias_no' => $this->bid->alias_no,
                'amount' => (float) $this->bid->amount,
                'kind' => $this->bid->kind?->value,
                'created_at' => $this->bid->created_at?->toIso8601String(),
            ],
        ];
    }
}
