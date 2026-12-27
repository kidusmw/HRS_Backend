<?php

namespace App\Support;

use App\Enums\RoomStatus;
use App\Models\Reservation;

final class BookingInventory
{
    public const ACTIVE_STATUSES = ['pending', 'confirmed', 'checked_in'];

    /**
     * Preserve the current inclusive calendar contract until turnover policy is approved.
     * This predicate does not by itself serialize competing database writers.
     */
    public static function hasConflictingReservation(Reservation $reservation): bool
    {
        return Reservation::query()
            ->where('room_id', $reservation->room_id)
            ->where('id', '!=', $reservation->id)
            ->whereIn('status', self::ACTIVE_STATUSES)
            ->whereDate('check_in', '<=', $reservation->check_out->toDateString())
            ->whereDate('check_out', '>=', $reservation->check_in->toDateString())
            ->exists();
    }

    public static function canCheckIn(Reservation $reservation): bool
    {
        $room = $reservation->room;

        return $room !== null
            && ! in_array($room->status, [RoomStatus::MAINTENANCE, RoomStatus::UNAVAILABLE], true)
            && ! Reservation::query()
                ->where('room_id', $room->id)
                ->where('id', '!=', $reservation->id)
                ->where('status', 'checked_in')
                ->exists();
    }
}
