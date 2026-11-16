<?php

namespace App\Actions\Bookings;

use App\Enums\BookingStatus;
use App\Enums\ListingStatus;
use App\Enums\PaymentStatus;
use App\Models\Booking;
use App\Notifications\BookingCancelledNotification;
use App\Services\Payment\PaymentGateway;
use App\Services\TractorJobLifecycle;

/**
 * The customer cancels a booking or tractor job. Shared by the cancel button
 * and Köməkçi's confirm card. Authorization (BookingPolicy::cancel) is the
 * caller's job.
 */
class CancelBooking
{
    public function __construct(private readonly PaymentGateway $gateway, private readonly TractorJobLifecycle $tractor) {}

    /**
     * Late cancellation of a committed job costs a fee (% of the agreed
     * price). Pending requests and early cancellations are free.
     */
    public function fee(Booking $booking): ?float
    {
        if ($booking->status === BookingStatus::Pending || $booking->agreed_price === null) {
            return null;
        }
        $deadline = $booking->cancellationDeadline();
        if ($deadline === null || ! now()->gt($deadline)) {
            return null;
        }
        $percent = $booking->isTractorJob()
            ? (float) config('marketplace.tractor.late_cancel_fee_percent', 15)
            : (float) config('marketplace.late_cancel_fee_percent', 15);

        return round((float) $booking->agreed_price * $percent / 100, 2);
    }

    /** @param  string[]  $relations  loaded on the booking before notifying */
    public function handle(Booking $booking, ?string $reason, array $relations = []): Booking
    {
        $booking->update([
            'status' => BookingStatus::Cancelled->value,
            'cancelled_at' => now(),
            'cancellation_reason' => $reason,
            'cancellation_fee' => $this->fee($booking),
        ]);

        if (! $booking->isOrder()
            && $booking->listing
            && $booking->listing->status === ListingStatus::Busy) {
            $booking->listing->update(['status' => ListingStatus::Available->value]);
        }

        // Refund any escrow held for this booking: the buyer gets their money
        // back. A late-cancellation fee (if owed) is settled separately.
        foreach ($booking->payments()->where('status', PaymentStatus::Held->value)->get() as $payment) {
            $this->gateway->refund($payment);
        }

        $booking->load($relations);
        if ($booking->isTractorJob()) {
            // Offers and invites close with it; whoever works it is told.
            $this->tractor->voidPendingTransfers($booking);
            $booking->load('payments');
            $this->tractor->closeLeftovers($booking);
            $this->tractor->notify([$booking->provider, $booking->operator], 'tractor_cancelled', $booking);

            return $booking;
        }
        if ($booking->provider_id) {
            $booking->provider?->notify(new BookingCancelledNotification($booking));
        }

        return $booking;
    }
}
