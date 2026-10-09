<?php

namespace App\Jobs;

use App\Services\Auction\AuctionEngine;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Closes one auction the second its time is up. Dispatched with a delay when
 * a run goes live and again after every anti-snipe extension; a stale copy
 * (the close moved) is a harmless no-op because the engine re-checks ends_at
 * under lock. The minute sweeper (`auctions:close-due`) remains the guarantee.
 */
class CloseAuction implements ShouldQueue
{
    use Queueable;

    public $tries = 3;

    public function __construct(public int $auctionId) {}

    public function handle(AuctionEngine $engine): void
    {
        // HƏRRAC (disabled): auctions are frozen, so an already-queued close
        // does nothing. Uncomment to bring them back.
        // $engine->close($this->auctionId);
    }
}
