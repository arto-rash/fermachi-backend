<?php

namespace App\Policies;

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Authorization is purely ownership/participant based so a single account can
 * act as both customer and provider. Per-`kind` rules keep goods orders from
 * using the scheduled-job-only transitions (start/scheduled).
 */
class BookingPolicy
{
    /** Statuses during which the price can still be negotiated. */
    protected const NEGOTIABLE = [BookingStatus::Pending, BookingStatus::Accepted, BookingStatus::Scheduled];

    public function before(User $user): ?bool
    {
        return $user->isAdmin() ? true : null;
    }

    public function view(User $user, Booking $booking): bool
    {
        return $this->isParticipant($user, $booking);
    }

    /**
     * Customers may back out while the request is still pending, or — once a
     * provider has committed — up to 6 hours before the scheduled start.
     * Work that has begun can no longer be cancelled.
     */
    public function cancel(User $user, Booking $booking): Response
    {
        if ($booking->customer_id !== $user->id) {
            return Response::deny('Only the customer can cancel a booking.');
        }

        if (! in_array($booking->status, self::NEGOTIABLE, true)) {
            return Response::deny('This booking can no longer be cancelled.');
        }

        if ($booking->status !== BookingStatus::Pending) {
            $deadline = $booking->cancellationDeadline();
            if ($deadline !== null && now()->gt($deadline)) {
                return Response::deny('Accepted bookings can be cancelled up to 6 hours before the scheduled time.');
            }
        }

        return Response::allow();
    }

    public function accept(User $user, Booking $booking): bool
    {
        return $booking->status === BookingStatus::Pending
            && $booking->provider_id === $user->id;
    }

    /**
     * Any member (except the requester) may claim an unclaimed open request.
     */
    public function claim(User $user, Booking $booking): bool
    {
        return $booking->isOpen() && $booking->customer_id !== $user->id;
    }

    public function decline(User $user, Booking $booking): bool
    {
        return $booking->status === BookingStatus::Pending
            && $booking->provider_id === $user->id;
    }

    /**
     * Customer or provider may propose/counter-propose a price while there is
     * a counterparty and the work has not started.
     */
    public function proposePrice(User $user, Booking $booking): bool
    {
        return $booking->provider_id !== null
            && in_array($booking->status, self::NEGOTIABLE, true)
            && in_array($user->id, [$booking->customer_id, $booking->provider_id], true);
    }

    /**
     * Only the party who did NOT make the current proposal can agree to it.
     */
    public function agreePrice(User $user, Booking $booking): bool
    {
        return $booking->quoted_price !== null
            && ! $booking->hasAgreedPrice()
            && $booking->price_proposed_by !== null
            && $booking->price_proposed_by !== $user->id
            && in_array($booking->status, self::NEGOTIABLE, true)
            && in_array($user->id, [$booking->customer_id, $booking->provider_id], true);
    }

    public function start(User $user, Booking $booking): Response
    {
        // Goods orders have no in-progress step.
        if ($booking->isOrder()) {
            return Response::deny('Goods orders have no start step.');
        }

        if (! in_array($booking->status, [BookingStatus::Accepted, BookingStatus::Scheduled], true)) {
            return Response::deny('Only accepted or scheduled jobs can be started.');
        }

        if ($booking->provider_id !== $user->id && $booking->operator_id !== $user->id) {
            return Response::deny('Only the provider or operator can start the job.');
        }

        if (! $booking->hasAgreedPrice()) {
            return Response::deny('Agree on a price with the customer before starting the job.');
        }

        return Response::allow();
    }

    public function complete(User $user, Booking $booking): Response
    {
        $isParty = $booking->provider_id === $user->id || $booking->operator_id === $user->id;
        if (! $isParty) {
            return Response::deny('Only the provider or operator can complete the job.');
        }

        $statusOk = $booking->isOrder()
            ? $booking->status === BookingStatus::Accepted
            : $booking->status === BookingStatus::InProgress;
        if (! $statusOk) {
            return Response::deny('The booking is not in a completable state.');
        }

        if (! $booking->hasAgreedPrice()) {
            return Response::deny('Agree on a price with the customer before completing.');
        }

        return Response::allow();
    }

    public function pay(User $user, Booking $booking): Response
    {
        $payable = $booking->isOrder()
            ? [BookingStatus::Completed]
            : [BookingStatus::Completed, BookingStatus::InProgress];

        if ($booking->customer_id !== $user->id || ! in_array($booking->status, $payable, true)) {
            return Response::deny('This booking cannot be paid right now.');
        }

        if ($booking->payments()->where('status', 'completed')->exists()) {
            return Response::deny('This booking has already been paid.');
        }

        return Response::allow();
    }

    public function review(User $user, Booking $booking): bool
    {
        return $booking->status === BookingStatus::Completed
            && $this->isParticipant($user, $booking);
    }

    protected function isParticipant(User $user, Booking $booking): bool
    {
        return in_array($user->id, array_filter([
            $booking->customer_id, $booking->provider_id, $booking->operator_id,
        ]), true);
    }
}
