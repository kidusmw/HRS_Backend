<?php

namespace App\Http\Controllers\Api\Shared;

use App\Http\Controllers\Controller;
use App\Http\Requests\Profile\UpdatePasswordRequest;
use App\Http\Requests\Profile\UpdateProfileRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\VerificationDelivery;
use App\Support\CurrentWriteAuthority;
use App\Support\Media;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use RuntimeException;

class ProfileController extends Controller
{
    /**
     * Return the authenticated user's profile.
     */
    public function show(Request $request): UserResource
    {
        $user = $request->user()->load('hotel');

        return new UserResource($user);
    }

    /**
     * Update the authenticated user's profile (name, email, phone, avatar).
     */
    public function update(UpdateProfileRequest $request): UserResource
    {
        $files = $request->hasFile('avatar') ? [$request->file('avatar')] : [];
        [$response, $oldAvatar] = Media::persistUploads($files, 'avatars', function (array $paths) use ($request) {
            $user = $this->lockedCurrentAccount($request);
            $validated = $request->validated();

            if (isset($validated['name'])) {
                $user->name = $validated['name'];
            }

            if (isset($validated['email'])) {
                $user->email = $validated['email'];
            }

            if (array_key_exists('phoneNumber', $validated)) {
                $user->phone_number = $validated['phoneNumber'] ?: null;
            }

            $oldAvatar = $user->avatar_path;
            if (! empty($validated['removeAvatar'])) {
                $user->avatar_path = null;
            }

            if ($paths !== []) {
                $user->avatar_path = $paths[0];
            }

            if (! $user->save()) {
                throw new RuntimeException('Profile was not persisted');
            }
            $user->load('hotel');

            return [new UserResource($user), $user->avatar_path !== $oldAvatar ? $oldAvatar : null];
        });

        // Cleanup only after account persistence; notification failure does not
        // undo a committed profile or delete its newly referenced avatar.
        Media::deleteIfUnreferenced($oldAvatar);

        if ($response->resource->wasChanged('email')) {
            VerificationDelivery::requireSent($response->resource);
        }

        return $response;
    }

    /**
     * Update the authenticated user's password.
     */
    public function updatePassword(UpdatePasswordRequest $request): JsonResponse
    {
        return DB::transaction(function () use ($request) {
            $user = $this->lockedCurrentAccount($request);
            $validated = $request->validated();

            if (! Hash::check($validated['currentPassword'], $user->password)) {
                return response()->json([
                    'message' => 'Current password is incorrect',
                ], 422);
            }

            $user->password = $validated['newPassword'];
            $user->save();
            Password::deleteToken($user);

            return response()->json([
                'message' => 'Password updated successfully',
            ]);
        });
    }

    private function lockedCurrentAccount(Request $request): User
    {
        return CurrentWriteAuthority::requireCurrent($request, lock: true);
    }
}
