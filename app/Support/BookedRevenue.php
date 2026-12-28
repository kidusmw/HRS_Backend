<?php

namespace App\Support;

use App\Models\Reservation;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;

final class BookedRevenue
{
    public const STATUSES = ['confirmed', 'checked_in', 'checked_out'];

    /**
     * Revenue periods use an inclusive first day and exclusive last day.
     * This does not change the separate inclusive inventory conflict policy.
     */
    public static function minorUnitsForPeriod(Builder $query, CarbonInterface $start, CarbonInterface $endExclusive): int
    {
        $rows = $query->whereIn('status', self::STATUSES)
            ->whereDate('check_in', '<', $endExclusive->toDateString())
            ->whereDate('check_out', '>', $start->toDateString())
            ->select(['id', 'status', 'check_in', 'check_out', 'total_amount'])
            ->lazyById();

        $total = 0;
        foreach ($rows as $reservation) {
            $total += self::allocation($reservation, $start, $endExclusive)['minor_units'];
        }

        return $total;
    }

    /**
     * Allocate stored ETB amounts across the original billed nights. Assign
     * remainder cents to the earliest nights, independently of report window.
     *
     * @return array{nights: int, minor_units: int}
     */
    public static function allocation(Reservation $reservation, CarbonInterface $start, CarbonInterface $endExclusive): array
    {
        $empty = ['nights' => 0, 'minor_units' => 0];
        if (! in_array($reservation->status, self::STATUSES, true)) {
            return $empty;
        }

        // Date-only UTC arithmetic keeps calendar-night counts independent of DST.
        $checkIn = CarbonImmutable::parse($reservation->check_in->toDateString(), 'UTC');
        $checkOut = CarbonImmutable::parse($reservation->check_out->toDateString(), 'UTC');
        $first = CarbonImmutable::parse($start->toDateString(), 'UTC');
        $last = CarbonImmutable::parse($endExclusive->toDateString(), 'UTC');
        if ($checkOut->lte($checkIn)) {
            Log::warning('Invalid billed date range in booked revenue', ['reservation_id' => $reservation->id]);

            return $empty;
        }

        $overlapStart = $checkIn->max($first);
        $overlapEnd = $checkOut->min($last);
        if ($overlapEnd->lte($overlapStart)) {
            return $empty;
        }

        $nights = (int) $checkIn->diffInDays($checkOut);
        $offset = (int) $checkIn->diffInDays($overlapStart);
        $included = (int) $overlapStart->diffInDays($overlapEnd);
        $amount = MinorUnits::parse($reservation->getRawOriginal('total_amount'));
        if ($amount === null) {
            // Never substitute today's room price for missing or invalid history.
            Log::warning('Invalid stored amount in booked revenue', ['reservation_id' => $reservation->id]);

            return ['nights' => $included, 'minor_units' => 0];
        }

        $base = intdiv($amount, $nights);
        $remainder = $amount % $nights;
        $extra = max(0, min($included, $remainder - $offset));

        return ['nights' => $included, 'minor_units' => $base * $included + $extra];
    }
}
