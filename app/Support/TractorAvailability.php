<?php

namespace App\Support;

use App\Enums\BookingKind;
use App\Enums\BookingStatus;
use App\Models\Booking;
use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * A tractor (or an operator) can't be on two jobs on the same day. Committed
 * jobs are those an offer was accepted on and that haven't finished or been
 * cancelled; their start_date–end_date ranges must not overlap.
 */
class TractorAvailability
{
    /** Statuses that hold a tractor's (or operator's) days. */
    public const COMMITTED = [BookingStatus::Accepted, BookingStatus::Scheduled, BookingStatus::InProgress];

    public static function tractorFree(int $equipmentId, CarbonInterface $start, CarbonInterface $end, ?int $ignoreBookingId = null): bool
    {
        return ! self::overlapping('equipment_id', $equipmentId, $start, $end, $ignoreBookingId)->exists();
    }

    public static function operatorFree(int $operatorId, CarbonInterface $start, CarbonInterface $end, ?int $ignoreBookingId = null): bool
    {
        return ! self::overlapping('operator_id', $operatorId, $start, $end, $ignoreBookingId)->exists();
    }

    /**
     * The days an operator already drives inside [start, end], as ranges.
     *
     * @return list<array{start: string, end: string}>
     */
    public static function operatorBusy(int $operatorId, CarbonInterface $start, CarbonInterface $end): array
    {
        return self::overlapping('operator_id', $operatorId, $start, $end, null)
            ->get(['start_date', 'end_date'])
            ->map(fn ($b) => ['start' => $b->start_date->toDateString(), 'end' => $b->end_date->toDateString()])
            ->values()
            ->all();
    }

    private static function overlapping(string $column, int $id, CarbonInterface $start, CarbonInterface $end, ?int $ignore)
    {
        return Booking::query()
            ->where('kind', BookingKind::TractorJob->value)
            ->where($column, $id)
            ->whereIn('status', array_map(fn ($s) => $s->value, self::COMMITTED))
            ->when($ignore, fn ($q) => $q->whereKeyNot($ignore))
            ->whereDate('start_date', '<=', $end->toDateString())
            ->whereDate('end_date', '>=', $start->toDateString());
    }

    /**
     * The days a tractor is already committed inside [start, end], as merged
     * ranges, and whether any day is still free (offers pick exact days).
     *
     * @return array{free: bool, busy: array<int, array{start: string, end: string}>}
     */
    public static function tractorDays(int $equipmentId, CarbonInterface $start, CarbonInterface $end): array
    {
        $busy = self::overlapping('equipment_id', $equipmentId, $start, $end, null)
            ->orderBy('start_date')
            ->get(['start_date', 'end_date'])
            ->map(fn ($b) => [
                'start' => max($b->start_date->toDateString(), $start->toDateString()),
                'end' => min($b->end_date->toDateString(), $end->toDateString()),
            ])
            ->values()
            ->all();
        $taken = 0;
        $cursor = null;
        foreach ($busy as $r) {
            $from = $cursor && $r['start'] <= $cursor ? Carbon::parse($cursor)->addDay()->toDateString() : $r['start'];
            if ($from <= $r['end']) {
                $taken += Carbon::parse($from)->diffInDays(Carbon::parse($r['end'])) + 1;
                $cursor = $r['end'];
            }
        }
        $days = (int) $start->copy()->startOfDay()->diffInDays($end->copy()->startOfDay()) + 1;

        return ['free' => $taken < $days, 'busy' => $busy];
    }
}
