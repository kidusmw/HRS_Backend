<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;

final class ReportingReservations
{
    /**
     * Current scheduled-or-in-house dashboard metric, not physical occupancy.
     * Overdue checked-in guests count until checkout; confirmed reservations
     * include both calendar endpoints under the existing reporting convention.
     */
    public static function scheduledOrInHouse(Builder $query, string $day): Builder
    {
        return $query->where(function (Builder $active) use ($day) {
            $active->where('status', 'checked_in')
                ->orWhere(function (Builder $confirmed) use ($day) {
                    $confirmed->where('status', 'confirmed')
                        ->whereDate('check_in', '<=', $day)
                        ->whereDate('check_out', '>=', $day);
                });
        });
    }
}
