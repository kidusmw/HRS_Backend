<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\SuperAdmin\StoreHotelRequest;
use App\Http\Requests\SuperAdmin\UpdateHotelRequest;
use App\Http\Resources\HotelResource;
use App\Models\Hotel;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\TimezoneService;
use App\Support\CurrentWriteAuthority;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class HotelController extends Controller
{
    use AuthorizesRequests;

    public function index(Request $request)
    {
        $query = Hotel::with('primaryAdmin');

        /**
         * Search by name, city, or country
         * Filter by timezone
         * Filter by has admin
         * Paginate the results
         * Return the results as a HotelResource collection
         */
        if ($search = $request->string('search')->toString()) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('city', 'like', "%{$search}%")
                    ->orWhere('country', 'like', "%{$search}%");
            });
        }

        if ($timezone = $request->string('timezone')->toString()) {
            $query->where('timezone', $timezone);
        }

        if ($request->boolean('hasAdmin')) {
            $query->whereNotNull('primary_admin_id');
        }

        $hotels = $query->paginate($request->integer('per_page', 15));

        return HotelResource::collection($hotels);
    }

    public function store(StoreHotelRequest $request)
    {
        return DB::transaction(function () use ($request) {
            CurrentWriteAuthority::requireCurrent(request(), lock: true);
            $validated = $request->validated();

            // Handle empty string from FormData for primary_admin_id
            if (isset($validated['primary_admin_id']) && $validated['primary_admin_id'] === '') {
                $validated['primary_admin_id'] = null;
            } elseif (isset($validated['primary_admin_id'])) {
                $validated['primary_admin_id'] = (int) $validated['primary_admin_id'];
            }

            // Automatically determine timezone from city and country
            if (! isset($validated['timezone']) && isset($validated['city']) && isset($validated['country'])) {
                $validated['timezone'] = TimezoneService::getTimezoneFromLocation($validated['city'], $validated['country']);
            }

            $hotel = Hotel::create($validated);

            // Sync admin user's hotel_id with hotel's primary_admin_id
            if ($hotel->primary_admin_id) {
                $admin = User::query()->where('role', UserRole::ADMIN->value)->lockForUpdate()->find($hotel->primary_admin_id);
                abort_unless($admin, 422, 'Primary administrator is no longer eligible');
                if ($admin) {
                    $admin->hotel_id = $hotel->id;
                    $admin->save();
                }
            }

            // Load primaryAdmin relationship for response
            $hotel->load('primaryAdmin');

            AuditLogger::logHotelCreated($hotel, auth()->user());

            return new HotelResource($hotel);
        });
    }

    public function show(int $id)
    {
        $hotel = Hotel::with('primaryAdmin')->findOrFail($id);

        return new HotelResource($hotel);
    }

    public function update(UpdateHotelRequest $request, int $id)
    {
        return DB::transaction(function () use ($request, $id) {
            CurrentWriteAuthority::requireCurrent(request(), lock: true);
            try {
                $hotel = Hotel::findOrFail($id);
            } catch (ModelNotFoundException $e) {
                \Log::error('Hotel not found for update', [
                    'hotel_id' => $id,
                    'request_data' => $request->all(),
                ]);

                return response()->json([
                    'message' => 'Hotel not found',
                    'error' => "Hotel with ID {$id} does not exist",
                ], 404);
            }

            $original = $hotel->getAttributes();

            $validated = $request->validated();

            // Handle primary_admin_id - check request directly for JSON requests
            if ($request->has('primary_admin_id')) {
                $primaryAdminId = $request->input('primary_admin_id');
                if ($primaryAdminId === '' || $primaryAdminId === null) {
                    $validated['primary_admin_id'] = null;
                } else {
                    // Validate that the user exists and is an admin
                    $user = User::query()->lockForUpdate()->find($primaryAdminId);
                    abort_unless($user && $user->role === UserRole::ADMIN, 422, 'Primary administrator is no longer eligible');
                    if ($user && $user->role === UserRole::ADMIN) {
                        $validated['primary_admin_id'] = (int) $primaryAdminId;
                    }
                }
            } elseif (isset($validated['primary_admin_id'])) {
                // Fallback to validated value if present
                if ($validated['primary_admin_id'] === '' || $validated['primary_admin_id'] === null) {
                    $validated['primary_admin_id'] = null;
                } else {
                    $validated['primary_admin_id'] = (int) $validated['primary_admin_id'];
                }
            }

            // Track the old primary admin before updating
            $oldPrimaryAdminId = $hotel->primary_admin_id;

            // Automatically determine timezone if city or country changed
            if ((isset($validated['city']) || isset($validated['country'])) && ! isset($validated['timezone'])) {
                $city = $validated['city'] ?? $hotel->city;
                $country = $validated['country'] ?? $hotel->country;
                if ($city && $country) {
                    $validated['timezone'] = TimezoneService::getTimezoneFromLocation($city, $country);
                }
            }

            $changes = array_intersect_key($validated, $original);
            $hotel->fill($validated);
            $hotel->save();

            // Sync admin user's hotel_id with hotel's primary_admin_id
            $newPrimaryAdminId = $hotel->primary_admin_id;

            // If primary admin changed, update the users' hotel_id accordingly
            if ($oldPrimaryAdminId !== $newPrimaryAdminId) {
                // Unassign the old primary admin from this hotel (if there was one)
                if ($oldPrimaryAdminId) {
                    $oldAdmin = User::find($oldPrimaryAdminId);
                    if ($oldAdmin && $oldAdmin->hotel_id === $hotel->id) {
                        $oldAdmin->hotel_id = null;
                        $oldAdmin->save();
                    }
                }

                // Assign the new primary admin to this hotel
                if ($newPrimaryAdminId) {
                    $newAdmin = User::query()->where('role', UserRole::ADMIN->value)->lockForUpdate()->find($newPrimaryAdminId);
                    abort_unless($newAdmin, 422, 'Primary administrator is no longer eligible');
                    if ($newAdmin) {
                        $newAdmin->hotel_id = $hotel->id;
                        $newAdmin->save();
                    }
                }
            }

            // Refresh the hotel from database and reload primaryAdmin relationship
            $hotel->refresh();
            $hotel->load('primaryAdmin');

            // Debug log to verify the save
            \Log::info('Hotel updated', [
                'hotel_id' => $hotel->id,
                'primary_admin_id' => $hotel->primary_admin_id,
                'primary_admin_name' => $hotel->primaryAdmin?->name,
            ]);

            AuditLogger::logHotelUpdated($hotel, $changes, auth()->user());

            return new HotelResource($hotel);
        });
    }

    public function destroy(int $id)
    {
        try {
            return DB::transaction(function () use ($id) {
                CurrentWriteAuthority::requireCurrent(request(), lock: true);
                $hotel = Hotel::query()->lockForUpdate()->findOrFail($id);

                // Authorize deletion
                $this->authorize('delete', $hotel);

                $hasFinancialHistory = Payment::query()
                    ->where(function ($query) use ($hotel) {
                        $query->whereHas('reservation.room', fn ($room) => $room->where('hotel_id', $hotel->id))
                            ->orWhereHas('reservationIntent', fn ($intent) => $intent->where('hotel_id', $hotel->id));
                    })->exists();
                $hasActiveStay = Reservation::query()->whereHas('room', fn ($room) => $room->where('hotel_id', $hotel->id))
                    ->where(function ($query) {
                        $query->where('status', 'checked_in')
                            ->orWhere(fn ($stay) => $stay->where('status', 'confirmed')->whereDate('check_out', '>=', today()));
                    })->exists();

                if ($hasFinancialHistory || $hasActiveStay) {
                    return response()->json(['message' => 'Cannot delete hotel with financial history or active reservations'], 422);
                }

                // Store hotel info before deletion for logging
                $hotelId = $hotel->id;
                $hotelName = $hotel->name;

                // Manually handle deletion of related records to ensure proper cleanup
                // This is more reliable than relying solely on database cascades

                // 1. Delete all reservations through rooms (cascade through rooms)
                $roomIds = $hotel->rooms()->pluck('id');
                if ($roomIds->isNotEmpty()) {
                    Reservation::whereIn('room_id', $roomIds)->delete();
                }

                // 2. Delete all rooms (cascade should handle this, but doing it explicitly)
                $hotel->rooms()->delete();

                // 3. Delete hotel settings (cascade should handle this)
                $hotel->settings()->delete();

                // 4. Unassign all users from this hotel (nullOnDelete should handle this)
                // But we'll do it explicitly to be safe
                $hotel->users()->update(['hotel_id' => null, 'supervisor_id' => null]);

                // 5. Unassign primary admin's hotel_id before deletion
                if ($hotel->primary_admin_id) {
                    $primaryAdmin = User::find($hotel->primary_admin_id);
                    if ($primaryAdmin && $primaryAdmin->hotel_id === $hotelId) {
                        $primaryAdmin->hotel_id = null;
                        $primaryAdmin->save();
                    }
                }

                // 6. Preserve the deletion audit independently of the removed hotel FK.
                AuditLogger::log('hotel.deleted', auth()->user(), null, [
                    'hotel_id' => $hotelId,
                    'hotel_name' => $hotelName,
                ]);

                // Now delete the hotel
                $hotel->delete();

                return response()->json(['message' => 'Hotel deleted successfully']);
            });
        } catch (QueryException $e) {
            // Handle database constraint violations
            \Log::error('Hotel deletion failed', [
                'hotel_id' => $id,
                'error' => $e->getMessage(),
                'code' => $e->getCode(),
            ]);

            return response()->json([
                'message' => 'Cannot delete hotel due to existing relationships',
                'error' => config('app.debug') ? $e->getMessage() : 'Please ensure all related records can be removed',
            ], 422);
        } catch (AuthorizationException $e) {
            return response()->json([
                'message' => 'Unauthorized to delete this hotel',
            ], 403);
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (ModelNotFoundException $e) {
            throw $e;
        } catch (\Exception $e) {
            \Log::error('Hotel deletion error', [
                'hotel_id' => $id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'message' => 'Failed to delete hotel',
                'error' => config('app.debug') ? $e->getMessage() : 'An error occurred',
            ], 500);
        }
    }
}
