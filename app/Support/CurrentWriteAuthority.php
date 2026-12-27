<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

final class CurrentWriteAuthority
{
    /**
     * Revalidate the admitted principal, without silently switching tenant or role.
     * Locking reads are used inside existing write transactions when supported.
     * Physical serialization must be qualified against the chosen production engine.
     */
    public static function requireCurrent(Request $request, bool $lock = false): User
    {
        abort_unless(AuthenticatedCredential::matches($request), 401);
        $principal = $request->user();
        $query = User::query();
        if ($lock) {
            $query->lockForUpdate();
        }

        $current = $query->find($principal->getKey());
        abort_unless($current && $current->active && $current->hasVerifiedEmail()
            && $current->role === $principal->role
            && $current->hotel_id === $principal->hotel_id
            && $current->email === $principal->email, 403, 'Account authority has changed');

        if ($request->headers->has('Authorization')) {
            $admitted = $principal->currentAccessToken();
            abort_unless($admitted instanceof PersonalAccessToken, 401);
            $tokens = $current->tokens()->whereKey($admitted->getKey());
            if ($lock) {
                $tokens->lockForUpdate();
            }
            $token = $tokens->first();
            $expiration = config('sanctum.expiration');
            abort_unless($token
                && hash_equals((string) $admitted->token, (string) $token->token)
                && $token->abilities === $admitted->abilities
                && (! $token->expires_at || $token->expires_at->isFuture())
                && (! $expiration || ($token->created_at && $token->created_at->gt(now()->subMinutes((int) $expiration)))), 401);
        } else {
            // Also reject changes to the credentials of an admitted session.
            abort_unless(hash_equals($principal->getAuthPassword(), $current->getAuthPassword())
                && $principal->getRememberToken() === $current->getRememberToken(), 401);
        }

        return $current;
    }
}
