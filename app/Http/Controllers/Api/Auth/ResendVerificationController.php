<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\VerificationDelivery;
use App\Support\RecoveryResponseTiming;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

final class ResendVerificationController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:1024'],
        ]);

        return RecoveryResponseTiming::run(function () use ($validated) {
            // Validate the current password and account state under the same lock
            // used by credential replacement. No credentials are issued here.
            $recipient = DB::transaction(function () use ($validated) {
                $user = User::where('email', $validated['email'])->lockForUpdate()->first();

                if (! $user || ! Hash::check($validated['password'], $user->password)
                    || ! $user->active || $user->hasVerifiedEmail()) {
                    return null;
                }

                return $user;
            });

            // Never hold the account lock during external email delivery.
            if ($recipient !== null) {
                VerificationDelivery::send($recipient);
            }

            // Identical body/status for missing, wrong-password, ineligible and
            // eligible accounts, including a failed delivery attempt.
            return response()->json([
                'message' => 'If your account is eligible, a verification email will be requested. Please try again later if needed.',
            ]);
        });

    }
}
