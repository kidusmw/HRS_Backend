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

        // Validate the original calendar values before Eloquent/Carbon can normalize them.
        $checkIn = self::storedCalendarDate($reservation->getRawOriginal('check_in'));
        $checkOut = self::storedCalendarDate($reservation->getRawOriginal('check_out'));
        if ($checkIn === null || $checkOut === null || $checkOut->lte($checkIn)) {
            Log::warning('Invalid billed date range in booked revenue', ['reservation_id' => $reservation->id]);

            return $empty;
        }

        // Date-only UTC arithmetic keeps calendar-night counts independent of DST.
        $first = CarbonImmutable::parse($start->toDateString(), 'UTC');
        $last = CarbonImmutable::parse($endExclusive->toDateString(), 'UTC');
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

    /**
     * DATE columns may be returned as YYYY-MM-DD or a database date-time
     * string (including Eloquent's SQLite serialization). Validate the full
     * representation and the actual calendar day, then discard the time.
     */
    private static function storedCalendarDate(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})(?: (?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9](?:\.[0-9]{1,6})?)?\z/', $value, $parts)) {
            return null;
        }

        $year = (int) $parts[1];
        $month = (int) $parts[2];
        $day = (int) $parts[3];
        if (! checkdate($month, $day, $year)) {
            return null;
        }

        return CarbonImmutable::createMidnightDate($year, $month, $day, 'UTC');
    }
}
