<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Log;

final class VerificationDelivery
{
    public static function send(User $user): bool
    {
        try {
            $user->sendEmailVerificationNotification();

            return true;
        } catch (\Throwable $exception) {
            // Provider exceptions can include request bodies, signed links or secrets.
            Log::warning('Email verification notification failed', [
                'user_id' => $user->id,
                'exception_type' => $exception::class,
            ]);

            return false;
        }
    }

    public static function requireSent(User $user): void
    {
        if (! self::send($user)) {
            throw new HttpResponseException(response()->json([
                'message' => 'Account changes saved. Verification email could not be sent. Request a new verification email.',
            ], 503));
        }
    }
}
