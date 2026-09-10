<?php

namespace App\Events;

use App\Models\Auction;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A run ended (sold, unsold, reserve not met, or cancelled). Pages showing the
 * lot swap the bid box for the outcome without a reload.
 */
class AuctionClosed implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public $queue = 'broadcasts';

    public function __construct(public Auction $auction) {}

    /** @return array<int, Channel> */
    public function broadcastOn(): array
    {
        return [new Channel('auction.'.$this->auction->id)];
    }

    public function broadcastAs(): string
    {
        return 'auction.closed';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        $a = $this->auction;

        return [
            'auction_id' => $a->id,
            'status' => $a->status?->value,
            'current_price' => $a->current_price !== null ? (float) $a->current_price : null,
            'hammer_price' => $a->hammer_price !== null ? (float) $a->hammer_price : null,
            'winner_alias_no' => $a->aliasOf($a->winner_id),
            'closed_at' => $a->closed_at?->toIso8601String(),
            'server_time' => now()->toIso8601String(),
        ];
    }
}
