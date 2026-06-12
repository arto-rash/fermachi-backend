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
     * Customers may back out while the request is still pending (free), or
     * after acceptance: free until the free-cancel deadline, with a
     * late-cancellation fee after it (computed in the controller).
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

        return Response::allow();
    }

    public function accept(User $user, Booking $booking): Response
    {
        if ($booking->status !== BookingStatus::Pending || $booking->provider_id !== $user->id) {
            return Response::deny('Only the provider of a pending booking can accept it.');
        }

        if ($booking->isExpired()) {
            return Response::deny('The scheduled time has passed — this request has expired. Ask the customer to book again.');
        }

        return Response::allow();
    }

    /**
     * A member (except the requester) may claim an unclaimed open request, as
     * long as its scheduled time hasn't passed AND they own equipment able to
     * do the work: only a tractor owner can take a tractor job, only a drone
     * owner a drone job, etc. (Listing the category counts as owning the gear.)
     */
    public function claim(User $user, Booking $booking): Response
    {
        if (! $booking->isOpen() || $booking->customer_id === $user->id) {
            return Response::deny('This request is not open for claiming.');
        }

        if ($booking->isExpired()) {
            return Response::deny('The scheduled time has passed — this request has expired.');
        }

        if ($booking->category !== null && ! $user->canServeCategory($booking->category)) {
            return Response::deny(
                'You need registered '.$booking->category->name.
                ' equipment to take this job. Add it under My Equipment first.'
            );
        }

        return Response::allow();
    }

    /**
     * A provider may back out of a job they accepted, as long as work hasn't
     * started. Open requests reopen for others; direct bookings are declined.
     */
    public function withdraw(User $user, Booking $booking): Response
    {
        if ($booking->provider_id !== $user->id) {
            return Response::deny('Only the provider can withdraw.');
        }

        $allowed = $booking->isOrder()
            ? [BookingStatus::Accepted]
            : [BookingStatus::Accepted, BookingStatus::Scheduled];

        if (! in_array($booking->status, $allowed, true)) {
            return Response::deny('This booking can no longer be withdrawn from.');
        }

        return Response::allow();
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
     * A proposal can be a price, a new time, or both.
     */
    public function agreePrice(User $user, Booking $booking): bool
    {
        $hasOpenProposal = ($booking->quoted_price !== null && ! $booking->hasAgreedPrice())
            || $booking->proposed_scheduled_for !== null;

        return $hasOpenProposal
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

        // No starting a job days ahead of time: at most N hours early.
        $window = (int) config('marketplace.start_window_hours', 2);
        if ($booking->scheduled_for !== null
            && now()->lt($booking->scheduled_for->copy()->subHours($window))) {
            return Response::deny('The job can only be started close to its scheduled time.');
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
        if ($booking->customer_id !== $user->id) {
            return Response::deny('Only the customer can pay.');
        }

        if ($booking->payments()->where('status', 'completed')->exists()) {
            return Response::deny('This booking has already been paid.');
        }

        $payable = $booking->isOrder()
            ? [BookingStatus::Completed]
            : [BookingStatus::Completed, BookingStatus::InProgress];

        // A cancelled booking is payable when a late-cancellation fee is owed.
        $owesCancellationFee = $booking->status === BookingStatus::Cancelled
            && $booking->cancellation_fee !== null
            && (float) $booking->cancellation_fee > 0;

        if (! in_array($booking->status, $payable, true) && ! $owesCancellationFee) {
            return Response::deny('This booking cannot be paid right now.');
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
