<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Resources\AuditLogResource;
use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class LogController extends Controller
{
    /**
     * Get all audit logs for the admin's hotel
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     * 
     * Returns a paginated list of audit logs for the hotel.
     * Supports filtering by user, action, and date range.
     * All logs are automatically filtered to the admin's hotel.
     */
    public function index(Request $request)
    {
        $user = auth()->user();
        $hotelId = $user->hotel_id;

        if (! $hotelId) {
            return response()->json([
                'message' => 'User is not associated with a hotel',
            ], 400);
        }

        $query = $this->visibleLogs((int) $hotelId);

        // Filter by user
        if ($userId = $request->integer('userId')) {
            $query->where('user_id', $userId);
        }

        // Filter by action (supports partial match)
        if ($action = $request->string('action')->toString()) {
            $query->where('action', 'like', "%{$action}%");
        }

        // Filter by date range
        if ($from = $request->date('from')) {
            $query->where('timestamp', '>=', $from);
        }

        if ($to = $request->date('to')) {
            // Add time to end of day for inclusive date range
            // Carbon is a library for working with dates and times in PHP
            $toDate = \Carbon\Carbon::parse($to)->endOfDay();
            $query->where('timestamp', '<=', $toDate);
        }

        // Order by most recent first
        $logs = $query->orderBy('timestamp', 'desc')
            ->paginate($request->integer('per_page', 15));

        return AuditLogResource::collection($logs);
    }

    /**
     * Get a specific audit log by ID
     * @param int $id
     * @return \Illuminate\Http\JsonResponse
     * 
     * Returns a single audit log entry.
     * Validates that the log belongs to the admin's hotel.
     */
    public function show(int $id)
    {
        $user = auth()->user();
        $hotelId = $user->hotel_id;

        if (! $hotelId) {
            return response()->json([
                'message' => 'User is not associated with a hotel',
            ], 400);
        }

        $log = $this->visibleLogs((int) $hotelId)->findOrFail($id);

        return new AuditLogResource($log);
    }

    /** Use exactly the same authorization predicate for list and detail. */
    private function visibleLogs(int $hotelId): Builder
    {
        return AuditLog::query()
            ->whereNotNull('hotel_id')
            ->where('hotel_id', $hotelId)
            ->whereHas('user', fn ($query) => $query->where('role', '!=', UserRole::SUPERADMIN->value))
            ->with(['user' => fn ($query) => $query->where('hotel_id', $hotelId), 'hotel']);
    }
}
