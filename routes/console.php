<?php

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Notifications\BookingExpiredNotification;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Pending requests nobody accepted before their scheduled time are dead weight:
// they can't be accepted any more (policy blocks it), so close them out and
// tell the customer to rebook. Runs hourly via the scheduler.
Artisan::command('bookings:expire-pending', function () {
    $expired = Booking::query()
        ->where('status', BookingStatus::Pending->value)
        // Tractor jobs stay open through their window (tractor-jobs:sweep).
        ->where('kind', '!=', 'tractor_job')
        ->whereNotNull('scheduled_for')
        ->where('scheduled_for', '<', now())
        ->with('customer')
        ->get();

    foreach ($expired as $booking) {
        $booking->update([
            'status' => BookingStatus::Cancelled->value,
            'cancelled_at' => now(),
            'cancellation_reason' => 'expired',
        ]);
        $booking->customer?->notify(new BookingExpiredNotification($booking));
    }

    $this->info("Expired {$expired->count()} pending booking(s).");
})->purpose('Cancel pending bookings whose scheduled time has passed');

Schedule::command('bookings:expire-pending')->hourly();
// Tractor jobs: reminders, lapsed invites, unfunded / operator-less cancels.
Schedule::command('tractor-jobs:sweep')->hourly()->withoutOverlapping();
// Köməkçi Pro: monthly renewals from the saved card, trial reminders.
Schedule::command('ai:plan-sweep')->hourly()->withoutOverlapping();

// Auctions (Hərrac): the minute tick is what actually closes a lot (a delayed
// job closes on the second when the queue is healthy); the hourly sweep handles
// lapsed reserve decisions, payment reminders and unpaid winners.
// HƏRRAC (disabled): auctions are switched off; uncomment to bring them back.
// Schedule::command('auctions:close-due')->everyMinute()->withoutOverlapping();
// Schedule::command('auctions:sweep')->hourly()->withoutOverlapping();

// Refresh the imported partner catalogue overnight, then trickle detail
// enrichment through the day so we never fire 17k detail requests at once.
// MARKET (disabled): no catalogue to refresh while the marketplace is off.
if (config('marketplace.market_enabled')) {
    Schedule::command('tapagro:sync')->dailyAt('03:00')->withoutOverlapping();
    // Seller contact details change rarely and cost 467 requests, so once a week.
    Schedule::command('tapagro:sync --stores')->weeklyOn(1, '03:40')->withoutOverlapping();
    Schedule::command('tapagro:sync --details --chunk=200')->hourly()->withoutOverlapping();
}

// Imported contact details are held on the seller's permission and for as long
// as it was given for. This drops the ones whose term has run out, so a
// temporary listing arrangement ends on its own rather than by remembering.
// It keeps running with the marketplace off: it's a promise to those sellers.
Schedule::command('tapaz:purge --expired')->dailyAt('04:10');
