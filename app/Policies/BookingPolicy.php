<?php

namespace App\Policies;

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\User;
use App\Support\TractorMatching;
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
        return $this->isParticipant($user, $booking)
            || ($booking->operator_id !== null && $booking->operator_id === $user->id)
            || $this->canSeeOpenTractorJob($user, $booking);
    }

    /**
     * An open tractor job is visible to an approved owner who offered on it or
     * has a tractor that fits it (the nearby feed links to it).
     */
    public function canSeeOpenTractorJob(User $user, Booking $booking): bool
    {
        if (! $booking->isTractorJob() || $booking->status !== BookingStatus::Pending || ! $user->isApprovedOwner()) {
            return false;
        }

        return $booking->offers()->where('provider_id', $user->id)->exists()
            || TractorMatching::tractorsFor($booking, $user)->isNotEmpty();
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

        // A won lot is a commitment: an unpaid order lapses on its own deadline.
        if ($booking->isAuctionOrder()) {
            return Response::deny('An auction order cannot be cancelled.');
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
            return Response::deny('The scheduled time has passed – this request has expired. Ask the customer to book again.');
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
            return Response::deny('The scheduled time has passed – this request has expired.');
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

        if ($booking->isAuctionOrder()) {
            return Response::deny('A seller cannot withdraw from a sold lot.');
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
        // A tractor job's price comes from the accepted offer, never haggled after.
        return ! $booking->isTractorJob()
            && $booking->provider_id !== null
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
        if ($booking->isTractorJob()) {
            return $this->tractorStart($user, $booking);
        }

        // Goods orders have no in-progress step.
        if ($booking->isOrder()) {
            return Response::deny('Goods orders have no start step.');
        }

        if (! in_array($booking->status, [BookingStatus::Accepted, BookingStatus::Scheduled], true)) {
            return Response::deny('Only accepted or scheduled jobs can be started.');
        }

        if ($booking->provider_id !== $user->id) {
            return Response::deny('Only the provider can start the job.');
        }

        if (! $booking->hasAgreedPrice()) {
            return Response::deny('Agree on a price with the customer before starting the job.');
        }

        if (! $booking->isFunded()) {
            return Response::deny('The customer must pay into escrow before the job can start.');
        }

        // No starting a job days ahead of time: at most N hours early.
        $window = (int) config('marketplace.start_window_hours', 2);
        if ($booking->scheduled_for !== null
            && now()->lt($booking->scheduled_for->copy()->subHours($window))) {
            return Response::deny('The job can only be started close to its scheduled time.');
        }

        return Response::allow();
    }

    /**
     * The provider confirms their side of the job is done ("mark done"). The
     * booking only finishes once the customer also confirms.
     */
    public function complete(User $user, Booking $booking): Response
    {
        // A tractor job is marked done by whoever works it (owner or operator).
        if ($booking->isTractorJob()) {
            if (! $this->worksIt($user, $booking)) {
                return Response::deny('Only the owner or the operator can mark the job done.');
            }
            if ($booking->status !== BookingStatus::InProgress || $booking->provider_done_at !== null) {
                return Response::deny('The job is not in progress.');
            }

            return Response::allow();
        }

        if ($booking->provider_id !== $user->id) {
            return Response::deny('Only the provider can mark the job done.');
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

        if (! $booking->isFunded()) {
            return Response::deny('The order must be paid into escrow before it can be marked done.');
        }

        return Response::allow();
    }

    /**
     * The customer confirms the job is done, releasing the escrowed payout. Only
     * after the provider has marked it done.
     */
    public function confirmDone(User $user, Booking $booking): Response
    {
        if ($booking->customer_id !== $user->id) {
            return Response::deny('Only the customer can confirm the job is done.');
        }

        if (! $booking->isFunded()) {
            return Response::deny('This order is not funded yet.');
        }

        if ($booking->provider_done_at === null) {
            return Response::deny('Wait for the provider to mark the job done first.');
        }

        if ($booking->customer_done_at !== null) {
            return Response::deny('You have already confirmed this job is done.');
        }

        $statusOk = $booking->isOrder()
            ? $booking->status === BookingStatus::Accepted
            : $booking->status === BookingStatus::InProgress;
        if (! $statusOk) {
            return Response::deny('This booking is not awaiting your confirmation.');
        }

        return Response::allow();
    }

    /**
     * Pay: either fund the escrow upfront (after the price is agreed) or settle a
     * late-cancellation fee. The amount is validated against totalDue elsewhere.
     */
    public function pay(User $user, Booking $booking): Response
    {
        if ($booking->customer_id !== $user->id) {
            return Response::deny('Only the customer can pay.');
        }

        // A cancelled booking is payable when a late-cancellation fee is owed.
        $owesCancellationFee = $booking->status === BookingStatus::Cancelled
            && $booking->cancellation_fee !== null
            && (float) $booking->cancellation_fee > 0;
        if ($owesCancellationFee) {
            return Response::allow();
        }

        // Otherwise this is the upfront escrow funding.
        if ($booking->isFunded()) {
            return Response::deny('This booking has already been paid.');
        }

        // A tractor job is funded once its operator is set, before the work.
        if ($booking->isTractorJob()) {
            return $booking->status === BookingStatus::Accepted && $booking->operator_id !== null
                ? Response::allow()
                : Response::deny('The job needs an operator before it can be paid.');
        }

        if (! $booking->hasAgreedPrice()) {
            return Response::deny('Agree on a price before paying.');
        }

        if (! in_array($booking->status, [BookingStatus::Accepted, BookingStatus::Scheduled, BookingStatus::InProgress], true)) {
            return Response::deny('This booking cannot be funded right now.');
        }

        return Response::allow();
    }

    public function review(User $user, Booking $booking): bool
    {
        return $booking->status === BookingStatus::Completed
            && ($this->isParticipant($user, $booking) || ($booking->isTractorJob() && $booking->operator_id === $user->id));
    }

    /** The owner or the operator of a tractor job. */
    protected function worksIt(User $user, Booking $booking): bool
    {
        return in_array($user->id, array_filter([$booking->provider_id, $booking->operator_id]), true);
    }

    /** Funded, operator set, and the first work day has come. */
    protected function tractorStart(User $user, Booking $booking): Response
    {
        if (! $this->worksIt($user, $booking)) {
            return Response::deny('Only the owner or the operator can start the job.');
        }
        if ($booking->status !== BookingStatus::Scheduled || $booking->operator_id === null || ! $booking->isFunded()) {
            return Response::deny('The job must be paid and have an operator before it starts.');
        }
        if (now()->lt($booking->workStartsAt())) {
            return Response::deny('The job can start on its first work day.');
        }

        return Response::allow();
    }

    protected function isParticipant(User $user, Booking $booking): bool
    {
        return in_array($user->id, array_filter([
            $booking->customer_id, $booking->provider_id,
        ]), true);
    }
}
