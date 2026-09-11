<?php

namespace App\Console\Commands;

use App\Enums\AuctionStatus;
use App\Enums\AuctionEventStatus;
use App\Models\Auction;
use App\Models\AuctionEvent;
use App\Services\Auction\AuctionEngine;
use Illuminate\Console\Command;

/**
 * The auction clock, run every minute: start scheduled lots whose time has
 * come, close live lots whose time is up, and warn watchers about lots that
 * are about to close. Everything goes through the engine, so a run that a
 * delayed job already closed is skipped, not closed twice.
 */
class CloseDueAuctions extends Command
{
    protected $signature = 'auctions:close-due';

    protected $description = 'Start scheduled auctions, close the ones whose time is up, and send ending-soon notices';

    public function handle(AuctionEngine $engine): int
    {
        $started = 0;
        Auction::query()
            ->where('status', AuctionStatus::Scheduled->value)
            ->whereNotNull('starts_at')
            ->where('starts_at', '<=', now())
            ->get()
            ->each(function (Auction $a) use ($engine, &$started) {
                if ($engine->goLive($a)) {
                    $started++;
                }
            });

        $closed = 0;
        Auction::query()
            ->where('status', AuctionStatus::Live->value)
            ->whereNotNull('ends_at')
            ->where('ends_at', '<=', now())
            ->pluck('id')
            ->each(function (int $id) use ($engine, &$closed) {
                if ($engine->close($id)) {
                    $closed++;
                }
            });

        $warned = $engine->notifyEndingSoon();

        // The sales themselves: the room opens on the day, and closes once
        // the last lot in it has fallen.
        $opened = 0;
        AuctionEvent::query()
            ->where('status', AuctionEventStatus::Scheduled->value)
            ->whereNotNull('starts_at')
            ->where('starts_at', '<=', now())
            ->get()
            ->each(function (AuctionEvent $e) use ($engine, &$opened) {
                if ($engine->openEvent($e)) {
                    $opened++;
                }
            });

        $finished = 0;
        AuctionEvent::query()
            ->where('status', AuctionEventStatus::Live->value)
            ->get()
            ->each(function (AuctionEvent $e) use ($engine, &$finished) {
                if ($engine->closeEventIfDone($e)) {
                    $finished++;
                }
            });

        $this->info("Started {$started}, closed {$closed}, ending-soon notices {$warned}, sales opened {$opened}, sales finished {$finished}.");

        return self::SUCCESS;
    }
}
