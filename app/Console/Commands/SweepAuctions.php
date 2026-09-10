<?php

namespace App\Console\Commands;

use App\Services\Auction\AuctionEngine;
use Illuminate\Console\Command;

/**
 * Hourly auction housekeeping: reserve decisions the seller let lapse, one
 * payment reminder to each winner, and orders nobody paid for by the deadline.
 */
class SweepAuctions extends Command
{
    protected $signature = 'auctions:sweep';

    protected $description = 'Expire lapsed reserve decisions, remind winners to pay, and release unpaid lots';

    public function handle(AuctionEngine $engine): int
    {
        $lapsed = $engine->sweepReserveDecisions();
        $reminded = $engine->remindPayment();
        $unpaid = $engine->sweepUnpaid();

        $this->info("Reserve decisions lapsed {$lapsed}, payment reminders {$reminded}, unpaid lots released {$unpaid}.");

        return self::SUCCESS;
    }
}
