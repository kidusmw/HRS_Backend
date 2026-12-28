<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\SuperAdmin\StoreUserRequest;
use App\Http\Requests\SuperAdmin\UpdateUserRequest;
use App\Http\Resources\UserResource;
use App\Models\Hotel;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\VerificationDelivery;
use App\Support\CurrentWriteAuthority;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class UserController extends Controller
{
    /**
     * Get all users
     *
     * @return JsonResponse
     *
     * This method returns a paginated list of users.
     * The users are filtered by the following criteria:
     * - Search by name or email
     * - Filter by role
     * - Filter by hotel
     * - Filter by active status
     *
     * The users are sorted by the following criteria:
     * - Name
     */
    public function index(Request $request)
    {
        $query = User::with('hotel');

        if ($search = $request->string('search')->toString()) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        if ($role = $request->string('role')->toString()) {
            // Normalize super_admin to superadmin for enum
            $roleEnum = match ($role) {
                'super_admin' => UserRole::SUPERADMIN,
                default => UserRole::tryFrom($role),
            };
            if ($roleEnum) {
                $query->where('role', $roleEnum);
            }
        }

        if ($hotelId = $request->integer('hotelId')) {
            $query->where('hotel_id', $hotelId);
        }

        if (! is_null($request->input('active'))) {
            $query->where('active', filter_var($request->input('active'), FILTER_VALIDATE_BOOLEAN));
        }

        $perPage = $request->integer('per_page', 15);
        // If per_page is 0 or a very large number, get all users (for frontend pagination)
        if ($perPage === 0 || $perPage > 10000) {
            $users = $query->get();

            return UserResource::collection($users);
        }

        $users = $query->paginate($perPage);

        return UserResource::collection($users);
    }

    /**
     * Create a new user
     *
     * @param  Request  $request
     * @return JsonResponse
     *
     * This method creates a new user.
     * The user is created with the following data:
     * - Name
     * - Email
     * - Password
     * - Role
     * - Hotel ID
     * - Active status
     *
     * The password is generated if not provided.
     * The email is verified at the time of creation.
     * The user is returned in the response.
     */
    public function store(StoreUserRequest $request)
    {
        $validated = $request->validated();

        // Normalize role: super_admin -> superadmin
        if (isset($validated['role']) && $validated['role'] === 'super_admin') {
            $validated['role'] = 'superadmin';
        }
        $validated['role'] = UserRole::from($validated['role']);

        // Generate password only if generatePassword is true
        $generatePassword = $validated['generatePassword'] ?? false;
        if ($generatePassword) {
            $validated['password'] = Str::random(12);
        } else {
            // Password is required (validated by Form Request), hash it
            $validated['password'] = \Hash::make($validated['password']);
        }

        // Remove generatePassword from validated data as it's not a database field
        unset($validated['generatePassword']);

        $validated['email_verified_at'] = now();

        return DB::transaction(function () use ($validated) {
            CurrentWriteAuthority::requireCurrent(request(), lock: true);
            $user = User::create($validated);

            // If user is an admin and assigned to a hotel, sync with hotel's primary_admin_id
            if ($user->role === UserRole::ADMIN && $user->hotel_id) {
                $hotel = Hotel::query()->lockForUpdate()->findOrFail($user->hotel_id);
                if ($hotel && ! $hotel->primary_admin_id) {
                    // If hotel has no primary admin, make this user the primary admin
                    $hotel->primary_admin_id = $user->id;
                    $hotel->save();
                }
            }

            AuditLogger::logUserCreated($user, auth()->user());
            $user->load('hotel');

            return new UserResource($user);
        });
    }

    /**
     * Get a user by ID
     *
     * @return JsonResponse
     *
     * This method returns a user by ID.
     * The user is returned in the response.
     */
    public function show(int $id)
    {
        $user = User::with('hotel')->findOrFail($id);

        return new UserResource($user);
    }

    /**
     * Update a user
     *
     * @param  Request  $request
     * @return JsonResponse
     *
     * This method updates a user.
     * The user is updated with the following data:
     * - Name
     * - Email
     * - Password
     * - Role
     * - Hotel ID
     * - Active status
     *
     * The password is updated if provided.
     * The user is returned in the response.
     */
    public function update(UpdateUserRequest $request, int $id)
    {
        $response = DB::transaction(function () use ($request, $id) {
            CurrentWriteAuthority::requireCurrent(request(), lock: true);
            $user = User::query()->lockForUpdate()->findOrFail($id);
            $original = $user->getAttributes();

            $validated = $request->validated();

            // Normalize role
            if (isset($validated['role']) && $validated['role'] === 'super_admin') {
                $validated['role'] = 'superadmin';
            }
            if (isset($validated['role'])) {
                $validated['role'] = UserRole::from($validated['role']);
            }

            // Track the old values before updating
            $oldHotelId = $user->hotel_id;
            $oldRole = $user->role;

            // Check if hotel_id is being updated (check request directly, not just validated, since null might not be in validated)
            $hotelIdChanged = false;
            $newHotelId = null;
            if ($request->has('hotel_id')) {
                $hotelIdChanged = true;
                $newHotelId = $request->input('hotel_id');
                // Ensure hotel_id is in validated array for fill()
                if ($newHotelId === null || $newHotelId === '') {
                    $validated['hotel_id'] = null;
                } else {
                    $validated['hotel_id'] = (int) $newHotelId;
                }
            }

            // Check if role is being updated
            // Compare the enum values properly (original might be string, validated is enum after normalization)
            $roleChanged = false;
            if (isset($validated['role'])) {
                $oldRoleValue = $oldRole instanceof UserRole ? $oldRole->value : $oldRole;
                $newRoleValue = $validated['role'] instanceof UserRole ? $validated['role']->value : $validated['role'];
                $roleChanged = $oldRoleValue !== $newRoleValue;
            }

            $changes = array_intersect_key($validated, $original);
            unset($changes['password']);
            $user->fill($validated);

            // A manager must not leave a hotel/role while still supervising
            // receptionists in that hotel. Reassignment is an explicit operation.
            if ($oldRole === UserRole::MANAGER
                && ($user->role !== UserRole::MANAGER || $user->hotel_id !== $oldHotelId)
                && $user->subordinates()->where('role', UserRole::RECEPTIONIST->value)
                    ->where('hotel_id', $oldHotelId)->exists()) {
                abort(422, 'Reassign supervised staff before changing this manager assignment');
            }
            if ($user->role === UserRole::RECEPTIONIST && $user->hotel_id !== $oldHotelId) {
                abort_unless($user->hotel_id && $user->supervisor_id
                    && User::query()->whereKey($user->supervisor_id)->where('hotel_id', $user->hotel_id)
                        ->where('role', UserRole::MANAGER->value)->lockForUpdate()->first(),
                    422, 'A current same-hotel manager is required as supervisor');
            }
            if ($user->role !== UserRole::RECEPTIONIST && $user->isDirty('role')) {
                $user->supervisor_id = null;
            }
            if (array_key_exists('password', $validated) && $validated['password']) {
                $user->password = $validated['password'];
            }
            $user->save();
            if ($user->wasChanged('password')) {
                $user->retireCredentials();
            }

            // If role changed from ADMIN to non-ADMIN, clear primary_admin_id from all hotels
            if ($roleChanged && $oldRole === UserRole::ADMIN && $user->role !== UserRole::ADMIN) {
                // User is no longer an admin, so they can't be a primary admin
                $hotelsWithThisAdmin = Hotel::where('primary_admin_id', $user->id)->get();
                foreach ($hotelsWithThisAdmin as $hotel) {
                    $hotel->primary_admin_id = null;
                    $hotel->save();
                }
            }

            // If user is an admin and hotel_id changed, sync with hotel's primary_admin_id
            if ($user->role === UserRole::ADMIN && $hotelIdChanged) {
                // If user is being unassigned from hotel (hotel_id set to null)
                // Clear primary_admin_id from ALL hotels where this user is the primary admin
                if ($newHotelId === null || $newHotelId === '') {
                    $hotelsWithThisAdmin = Hotel::where('primary_admin_id', $user->id)->get();
                    foreach ($hotelsWithThisAdmin as $hotel) {
                        $hotel->primary_admin_id = null;
                        $hotel->save();
                    }
                } else {
                    // User is being assigned to a hotel (or reassigned to a different hotel)
                    $newHotelIdInt = (int) $newHotelId;

                    // If user was primary admin of old hotel, unassign them from that hotel
                    if ($oldHotelId && $oldHotelId !== $newHotelIdInt) {
                        $oldHotel = Hotel::where('primary_admin_id', $user->id)
                            ->where('id', $oldHotelId)
                            ->first();
                        if ($oldHotel) {
                            $oldHotel->primary_admin_id = null;
                            $oldHotel->save();
                        }
                    }

                    // If user is assigned to a new hotel, make them the primary admin if no primary admin exists
                    $newHotel = Hotel::find($newHotelIdInt);
                    if ($newHotel && ! $newHotel->primary_admin_id) {
                        $newHotel->primary_admin_id = $user->id;
                        $newHotel->save();
                    }
                }
            }

            // If role changed to ADMIN and user has a hotel, sync with hotel's primary_admin_id
            if ($roleChanged && $oldRole !== UserRole::ADMIN && $user->role === UserRole::ADMIN && $user->hotel_id) {
                // User just became an admin and has a hotel assignment
                $hotel = Hotel::find($user->hotel_id);
                if ($hotel && ! $hotel->primary_admin_id) {
                    // If hotel has no primary admin, make this user the primary admin
                    $hotel->primary_admin_id = $user->id;
                    $hotel->save();
                }
            }
            $user->load('hotel');

            AuditLogger::logUserUpdated($user, $changes, auth()->user());

            return new UserResource($user);
        });

        if ($response->resource->wasChanged('email')) {
            VerificationDelivery::requireSent($response->resource);
        }

        return $response;
    }

    /**
     * Activate a user
     *
     * @return JsonResponse
     *
     * This method activates a user.
     * The user is activated and returned in the response.
     */
    public function activate(int $id)
    {
        return DB::transaction(function () use ($id) {
            CurrentWriteAuthority::requireCurrent(request(), lock: true);
            $user = User::query()->lockForUpdate()->findOrFail($id);
            $user->active = true;
            $user->save();

            // Log the activation
            AuditLogger::log('User Activated', auth()->user(), $user->hotel_id, [
                'user_id' => $user->id,
                'user_name' => $user->name,
                'user_email' => $user->email,
            ]);

            return response()->json(['message' => 'User activated']);
        });
    }

    /**
     * Deactivate a user
     *
     * @return JsonResponse
     *
     * This method deactivates a user.
     * The user is deactivated and returned in the response.
     */
    public function deactivate(int $id)
    {
        return DB::transaction(function () use ($id) {
            CurrentWriteAuthority::requireCurrent(request(), lock: true);
            $user = User::query()->lockForUpdate()->findOrFail($id);
            $user->active = false;
            $user->save();

            // Log the deactivation
            AuditLogger::log('User Deactivated', auth()->user(), $user->hotel_id, [
                'user_id' => $user->id,
                'user_name' => $user->name,
                'user_email' => $user->email,
            ]);

            return response()->json(['message' => 'User deactivated']);
        });
    }

    /**
     * Invalidate existing password credentials and initiate one-time recovery.
     */
    public function resetPassword(int $id)
    {
        [$user, $resetToken] = DB::transaction(function () use ($id) {
            CurrentWriteAuthority::requireCurrent(request(), lock: true);
            $user = User::query()->lockForUpdate()->findOrFail($id);

            // The replacement password is never delivered or returned.
            $user->forceFill([
                'password' => Str::random(64),
                'remember_token' => Str::random(60),
            ])->save();
            $user->tokens()->delete();

            // The existing database-backed broker replaces the prior reset token.
            $resetToken = Password::createToken($user);

            AuditLogger::log('user.password_reset', auth()->user(), null, [
                'user_id' => $user->id,
                'user_name' => $user->name,
                'user_email' => $user->email,
            ]);

            return [$user, $resetToken];
        });

        // Send only after successful database persistence. Delivery failure
        // must not restore compromised credentials or expose transport details.
        try {
            $user->sendPasswordResetNotification($resetToken);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Previous credentials invalidated. Recovery email delivery failed; use password recovery or retry.',
            ], 503);
        }

        return response()->json([
            'message' => 'Password reset initiated. A recovery link has been sent to the user.',
        ]);
    }

    /**
     * Delete a user
     *
     * @return JsonResponse
     *
     * This method deletes a user.
     * Before deletion, it:
     * - Prevents deleting yourself
     * - Clears the user's primary_admin_id from any hotels if they are an admin
     * - Logs the deletion
     *
     * The user is permanently deleted from the database.
     */
    public function destroy(int $id)
    {
        try {
            return DB::transaction(function () use ($id) {
                CurrentWriteAuthority::requireCurrent(request(), lock: true);
                $user = User::query()->lockForUpdate()->findOrFail($id);

                // Prevent deleting yourself
                if ($user->id === auth()->id()) {
                    return response()->json([
                        'message' => 'You cannot delete your own account',
                    ], 422);
                }

                if ($user->role === UserRole::MANAGER
                    && $user->subordinates()->where('role', UserRole::RECEPTIONIST->value)
                        ->where('hotel_id', $user->hotel_id)->exists()) {
                    abort(422, 'Reassign supervised staff before deleting this manager');
                }

                if ($user->ownsFinancialRecords()) {
                    return response()->json([
                        'message' => 'Cannot delete an account with financial records',
                    ], 422);
                }

                // Store user info before deletion for logging
                $userId = $user->id;
                $userName = $user->name;
                $userHotelId = $user->hotel_id;
                $userRole = $user->role;

                // If user is an admin and is primary admin of any hotel, clear that relationship
                if ($userRole === UserRole::ADMIN) {
                    $hotelsWithThisAdmin = Hotel::where('primary_admin_id', $user->id)->get();
                    foreach ($hotelsWithThisAdmin as $hotel) {
                        $hotel->primary_admin_id = null;
                        $hotel->save();
                    }
                }

                // Log the deletion before deleting the user
                AuditLogger::log('user.deleted', auth()->user(), $userHotelId, [
                    'user_id' => $userId,
                    'user_name' => $userName,
                    'user_role' => $userRole->value,
                ]);

                // Delete the user
                $user->delete();

                return response()->json(['message' => 'User deleted successfully']);
            });
        } catch (ModelNotFoundException $e) {
            return response()->json([
                'message' => 'User not found',
                'error' => "User with ID {$id} does not exist",
            ], 404);
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (\Exception $e) {
            \Log::error('User deletion error', [
                'user_id' => $id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'message' => 'Failed to delete user',
                'error' => config('app.debug') ? $e->getMessage() : 'An error occurred',
            ], 500);
        }
    }
}
