<?php

namespace App\Http\Controllers\Api\Customer;

use App\Enums\RoomStatus;
use App\Http\Controllers\Controller;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Models\Room;
use App\Support\BookingInventory;
use Carbon\Carbon;
use Illuminate\Http\Request;

class AvailabilityController extends Controller
{
    /**
     * Get availability by room type for a hotel and date range (public, no auth required)
     */
    public function show(Request $request, int $hotelId)
    {
        Hotel::findOrFail($hotelId);

        $startDate = $request->input('start');
        $endDate = $request->input('end');

        if (! $startDate || ! $endDate) {
            return response()->json([
                'message' => 'start and end date parameters are required (YYYY-MM-DD format)',
            ], 400);
        }

        try {
            $start = Carbon::parse($startDate)->startOfDay();
            $end = Carbon::parse($endDate)->startOfDay();
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Invalid date format. Use YYYY-MM-DD',
            ], 400);
        }

        if ($start->gte($end)) {
            return response()->json([
                'message' => 'End date must be after start date',
            ], 400);
        }

        // Get all rooms for this hotel, grouped by type
        // We'll filter by availability status when counting
        $rooms = Room::where('hotel_id', $hotelId)
            ->get()
            ->groupBy('type');

        // Get all reservations that might overlap with the date range
        $reservations = Reservation::whereHas('room', function ($q) use ($hotelId) {
            $q->where('hotel_id', $hotelId);
        })
            ->whereIn('status', BookingInventory::ACTIVE_STATUSES)
            ->whereDate('check_in', '<=', $end->toDateString())
            ->whereDate('check_out', '>=', $start->toDateString())
            ->get()
            ->groupBy('room_id');

        // Build availability by room type for the entire date range
        $availabilityByType = [];

        foreach ($rooms as $type => $typeRooms) {
            $availableCount = 0;
            $minPrice = null;

            foreach ($typeRooms as $room) {
                // Only consider rooms that are available (not in maintenance, unavailable, or occupied)
                if ($room->status !== RoomStatus::AVAILABLE) {
                    continue;
                }

                if (! isset($reservations[$room->id])) {
                    $availableCount++;
                    if ($minPrice === null || $room->price < $minPrice) {
                        $minPrice = (float) $room->price;
                    }
                }
            }

            $availabilityByType[] = [
                'type' => $type,
                'totalRooms' => $typeRooms->count(),
                'availableRooms' => $availableCount,
                'priceFrom' => $availableCount > 0 ? $minPrice : null,
            ];
        }

        return response()->json([
            'data' => $availabilityByType,
        ]);
    }
}
