<?php

namespace App\Policies;

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\User;

/**
 * Authorization is purely ownership/participant based so a single account can
 * act as both customer and provider. Per-`kind` rules keep goods orders from
 * using the scheduled-job-only transitions (start/scheduled).
 */
class BookingPolicy
{
    public function before(User $user): ?bool
    {
        return $user->isAdmin() ? true : null;
    }

    public function view(User $user, Booking $booking): bool
    {
        return $this->isParticipant($user, $booking);
    }

    public function cancel(User $user, Booking $booking): bool
    {
        if ($booking->status?->isTerminal()) {
            return false;
        }

        return $booking->customer_id === $user->id;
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

    public function start(User $user, Booking $booking): bool
    {
        // Goods orders have no in-progress step.
        if ($booking->isOrder()) {
            return false;
        }

        if (! in_array($booking->status, [BookingStatus::Accepted, BookingStatus::Scheduled], true)) {
            return false;
        }

        return $booking->provider_id === $user->id || $booking->operator_id === $user->id;
    }

    public function complete(User $user, Booking $booking): bool
    {
        $isParty = $booking->provider_id === $user->id || $booking->operator_id === $user->id;
        if (! $isParty) {
            return false;
        }

        return $booking->isOrder()
            ? $booking->status === BookingStatus::Accepted
            : $booking->status === BookingStatus::InProgress;
    }

    public function pay(User $user, Booking $booking): bool
    {
        $payable = $booking->isOrder()
            ? [BookingStatus::Completed]
            : [BookingStatus::Completed, BookingStatus::InProgress];

        return $booking->customer_id === $user->id
            && in_array($booking->status, $payable, true);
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
