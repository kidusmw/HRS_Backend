<?php

namespace App\Services;

use App\Enums\RoomStatus;
use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;
use App\Support\BookedRevenue;
use App\Support\ReportingReservations;

class MetricService
{
    /**
     * Get dashboard metrics for SuperAdmin
     *
     * Calculates system-wide metrics including:
     * - Total hotels, users by role
     * - Total active bookings (excluding cancelled)
     * - Current room occupancy (checked_in + confirmed active reservations)
     * - Available rooms (considering room status)
     * - Booking and occupancy trends over last 6 months
     */
    public function getDashboardMetrics(): array
    {
        $usersByRole = User::query()
            ->selectRaw('role, COUNT(*) as aggregate')
            ->groupBy('role')
            ->toBase()
            ->pluck('aggregate', 'role');

        // Preserve the existing frontend role keys, including roles with zero users.
        $normalized = [];
        foreach (UserRole::cases() as $role) {
            $key = $role->value;
            $normalized[$key === 'superadmin' ? 'super_admin' : $key] = (int) ($usersByRole[$key] ?? 0);
        }

        $activeReservations = ReportingReservations::scheduledOrInHouse(Reservation::query(), now()->toDateString());
        $occupiedRooms = (clone $activeReservations)->distinct('room_id')->count('room_id');
        $availableRooms = Room::where('status', RoomStatus::AVAILABLE)
            ->whereNotIn('id', (clone $activeReservations)->select('room_id'))
            ->count();

        // Total bookings: count all reservations except cancelled ones
        // This represents all bookings that were made, regardless of current status
        $totalBookings = Reservation::where('status', '!=', 'cancelled')->count();

        // Get booking trends for last 6 months
        $bookingTrends = $this->getBookingTrends();

        // Get room occupancy trends for last 6 months
        $occupancyTrends = $this->getOccupancyTrends();

        return [
            'hotels' => Hotel::count(),
            'usersByRole' => $normalized,
            'totalBookings' => $totalBookings,
            'rooms' => [
                'available' => max(0, $availableRooms),
                'occupied' => $occupiedRooms,
            ],
            'bookingTrends' => $bookingTrends,
            'occupancyTrends' => $occupancyTrends,
        ];
    }

    /**
     * Booking counts use creation dates; booked revenue uses billed stay nights.
     */
    private function getBookingTrends(): array
    {
        $months = [];
        $start = now()->startOfMonth()->subMonths(5);

        for ($i = 0; $i < 6; $i++) {
            $monthStart = $start->copy()->addMonths($i);
            $nextMonth = $monthStart->copy()->addMonth();
            $bookings = Reservation::where('created_at', '>=', $monthStart)
                ->where('created_at', '<', $nextMonth)
                ->where('status', '!=', 'cancelled')
                ->count();

            $months[] = [
                'month' => $monthStart->format('M'),
                'bookings' => $bookings,
                'revenue' => BookedRevenue::minorUnitsForPeriod(Reservation::query(), $monthStart, $nextMonth) / 100,
            ];
        }

        return $months;
    }

    /**
     * Get room occupancy trends for the last 6 months
     *
     * For each month, calculates:
     * - Number of rooms that had active reservations during that month
     * - Number of available rooms (total - occupied)
     *
     * Occupancy calculation logic:
     * - A room is considered occupied if it has a reservation that overlaps with the month
     * - Includes both 'checked_in' and 'confirmed' status reservations
     * - A reservation overlaps with a month if:
     *   1. Reservation starts in this month (check_in between monthStart and monthEnd), OR
     *   2. Reservation ends in this month (check_out between monthStart and monthEnd), OR
     *   3. Reservation spans the entire month (check_in <= monthStart AND check_out >= monthEnd)
     *
     * Available rooms calculation:
     * - Total rooms minus occupied rooms
     * - Note: This is a simplified calculation. For more accuracy, should also consider
     *   room status (maintenance, unavailable), but for trend analysis this is acceptable
     */
    private function getOccupancyTrends(): array
    {
        $months = [];
        $now = now()->startOfMonth();
        $totalRooms = Room::count();

        // Iterate through last 6 months (from 5 months ago to current month)
        for ($i = 5; $i >= 0; $i--) {
            $monthStart = $now->copy()->subMonths($i);
            $monthEnd = $monthStart->copy()->endOfMonth();

            // Count rooms that had active reservations during this month
            // For historical months, we need to count all reservations that overlapped the month,
            // regardless of their current status (as long as they weren't cancelled)
            // This ensures accurate historical occupancy data
            // Normalize dates to start of day for accurate date comparisons
            $monthStartDay = $monthStart->copy()->startOfDay();
            $monthEndDay = $monthEnd->copy()->startOfDay();

            // Find all reservations that overlapped this month (based on check_in/check_out dates)
            // Exclude only cancelled reservations - all other statuses count if they overlapped the month
            $occupiedRooms = Reservation::where('status', '!=', 'cancelled')
                ->where(function ($query) use ($monthStartDay, $monthEndDay) {
                    $query->where(function ($q) use ($monthStartDay, $monthEndDay) {
                        // Case 1: Reservation starts in this month
                        // Use whereDate for accurate date-only comparisons
                        $q->whereDate('check_in', '>=', $monthStartDay)
                            ->whereDate('check_in', '<=', $monthEndDay);
                    })->orWhere(function ($q) use ($monthStartDay, $monthEndDay) {
                        // Case 2: Reservation ends in this month
                        $q->whereDate('check_out', '>=', $monthStartDay)
                            ->whereDate('check_out', '<=', $monthEndDay);
                    })->orWhere(function ($q) use ($monthStartDay, $monthEndDay) {
                        // Case 3: Reservation spans the entire month
                        // (starts before or on month start, ends after or on month end)
                        $q->whereDate('check_in', '<=', $monthStartDay)
                            ->whereDate('check_out', '>=', $monthEndDay);
                    });
                })
                ->distinct('room_id')
                ->count('room_id');

            // Available rooms = total rooms - occupied rooms
            // Using max(0, ...) to ensure we never return negative values
            $availableRooms = max(0, $totalRooms - $occupiedRooms);

            $months[] = [
                'month' => $monthStart->format('M'),
                'occupied' => $occupiedRooms,
                'available' => $availableRooms,
            ];
        }

        return $months;
    }
}
