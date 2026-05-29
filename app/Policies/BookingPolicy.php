<?php

namespace App\Policies;

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\User;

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

        return $booking->farmer_id === $user->id;
    }

    public function accept(User $user, Booking $booking): bool
    {
        if ($booking->status !== BookingStatus::Pending) {
            return false;
        }

        // Owner accepting their own booking, or any owner if not yet assigned
        return $user->isOwner();
    }

    public function decline(User $user, Booking $booking): bool
    {
        if ($booking->status !== BookingStatus::Pending) {
            return false;
        }

        return $user->isOwner() && ($booking->owner_id === null || $booking->owner_id === $user->id);
    }

    public function start(User $user, Booking $booking): bool
    {
        if (! in_array($booking->status, [BookingStatus::Accepted, BookingStatus::Scheduled], true)) {
            return false;
        }

        return $booking->owner_id === $user->id || $booking->operator_id === $user->id;
    }

    public function complete(User $user, Booking $booking): bool
    {
        if ($booking->status !== BookingStatus::InProgress) {
            return false;
        }

        return $booking->owner_id === $user->id || $booking->operator_id === $user->id;
    }

    public function pay(User $user, Booking $booking): bool
    {
        return $booking->farmer_id === $user->id && in_array($booking->status, [
            BookingStatus::Completed,
            BookingStatus::InProgress,
        ], true);
    }

    public function review(User $user, Booking $booking): bool
    {
        return $booking->status === BookingStatus::Completed
            && $this->isParticipant($user, $booking);
    }

    protected function isParticipant(User $user, Booking $booking): bool
    {
        return in_array($user->id, array_filter([
            $booking->farmer_id, $booking->owner_id, $booking->operator_id,
        ]), true);
    }
}
