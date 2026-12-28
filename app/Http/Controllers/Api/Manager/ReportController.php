<?php

namespace App\Http\Controllers\Api\Manager;

use App\Enums\RoomStatus;
use App\Http\Controllers\Controller;
use App\Models\Reservation;
use App\Models\Room;
use App\Support\BookedRevenue;
use Carbon\Carbon;
use Illuminate\Http\Request;

class ReportController extends Controller
{
    public function index(Request $request)
    {
        $manager = $request->user();
        $hotelId = $manager->hotel_id;

        // Handle case where manager doesn't have a hotel_id assigned
        if ($hotelId === null) {
            return response()->json([
                'data' => [
                    'occupancy' => [
                        'rate' => 0,
                        'roomsOccupied' => 0,
                        'roomsAvailable' => 0,
                    ],
                    'revenue' => [
                        'total' => 0,
                        'byRoomType' => [],
                    ],
                    'bookings' => [
                        'total' => 0,
                        'bySource' => [],
                        'cancellations' => 0,
                    ],
                    'metrics' => [
                        'adr' => 0,
                        'revpar' => 0,
                    ],
                ],
            ]);
        }

        $range = $request->input('range', 'last_30_days');
        [$start, $end] = $this->resolveRange($range);

        $endExclusive = $end->copy()->addDay()->startOfDay();
        $days = (int) $start->diffInDays($endExclusive);
        $roomsCount = Room::where('hotel_id', $hotelId)->count();

        // Get reservations that overlap with the date range
        // A reservation overlaps if: check_in <= end AND check_out >= start
        $reservations = Reservation::with('room')
            ->whereHas('room', function ($q) use ($hotelId) {
                $q->where('hotel_id', $hotelId);
            })
            ->whereDate('check_in', '<=', $end->toDateString())
            ->whereDate('check_out', '>=', $start->toDateString())
            ->get();

        $revenueMinor = 0;
        $occupiedNights = 0;
        $cancellations = 0;
        $totalBookings = 0;
        $revenueByRoomType = [];
        $bookingsBySource = [];

        foreach ($reservations as $res) {
            $roomType = $res->room->type ?? 'Unknown';
            // Determine source: walk-in bookings use 'walk-in', others default to 'web'
            $source = $res->is_walk_in ? 'walk-in' : ($res->source ?? 'web');

            $allocation = BookedRevenue::allocation($res, $start, $endExclusive);
            if ($allocation['nights'] > 0) {
                $occupiedNights += $allocation['nights'];
                $revenueMinor += $allocation['minor_units'];
                $revenueByRoomType[$roomType] = ($revenueByRoomType[$roomType] ?? 0) + $allocation['minor_units'];
            }

            $totalBookings++;

            if ($res->status === 'cancelled') {
                $cancellations++;
            }

            // Track bookings by source
            $bookingsBySource[$source] = ($bookingsBySource[$source] ?? 0) + 1;
        }

        $revenue = $revenueMinor / 100;
        $availableRoomNights = $roomsCount * $days;
        $occupancyRate = $availableRoomNights > 0
            ? round(($occupiedNights / $availableRoomNights) * 100, 2)
            : 0;

        $adr = $occupiedNights > 0 ? round($revenue / $occupiedNights, 2) : 0;
        $revpar = $availableRoomNights > 0 ? round($revenue / $availableRoomNights, 2) : 0;

        // Calculate rooms occupied/available based on room status to match receptionist pages
        // This provides current state rather than historical average
        $roomsOccupied = Room::where('hotel_id', $hotelId)
            ->where('status', RoomStatus::OCCUPIED)
            ->count();
        $roomsAvailable = Room::where('hotel_id', $hotelId)
            ->where('status', RoomStatus::AVAILABLE)
            ->count();

        // Format revenue by room type
        $revenueByRoomTypeFormatted = array_map(function ($type, $rev) {
            return ['type' => $type, 'revenue' => $rev / 100];
        }, array_keys($revenueByRoomType), $revenueByRoomType);

        // Format bookings by source
        $bookingsBySourceFormatted = array_map(function ($source, $count) {
            return ['source' => $source, 'count' => $count];
        }, array_keys($bookingsBySource), $bookingsBySource);

        return response()->json([
            'data' => [
                'occupancy' => [
                    'rate' => $occupancyRate,
                    'roomsOccupied' => $roomsOccupied,
                    'roomsAvailable' => $roomsAvailable,
                ],
                'revenue' => [
                    'total' => round($revenue, 2),
                    'byRoomType' => $revenueByRoomTypeFormatted,
                ],
                'bookings' => [
                    'total' => $totalBookings,
                    'bySource' => $bookingsBySourceFormatted,
                    'cancellations' => $cancellations,
                ],
                'metrics' => [
                    'adr' => $adr,
                    'revpar' => $revpar,
                ],
            ],
        ]);
    }

    private function resolveRange(string $range): array
    {
        $today = Carbon::today();

        return match ($range) {
            'today' => [$today, $today],
            'yesterday' => [$today->copy()->subDay(), $today->copy()->subDay()],
            'last_7_days', 'last_7' => [$today->copy()->subDays(6), $today],
            'last_30_days', 'last_30' => [$today->copy()->subDays(29), $today],
            'six_months' => [$today->copy()->subMonthsNoOverflow(6), $today],
            'yearly', 'year' => [$today->copy()->subYear(), $today],
            default => [$today->copy()->subDays(29), $today],
        };
    }
}
