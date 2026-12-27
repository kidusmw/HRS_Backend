<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

final class AuthenticatedCredential
{
    public static function matches(Request $request): bool
    {
        // auth:sanctum is the only authority for the authenticated principal.
        $user = $request->user();

        if (! $user instanceof User) {
            return false;
        }

        // Sanctum can prefer a session over a supplied bearer token. Reject
        // credentials that were not used to authenticate this request; never
        // resolve a second principal or bypass Sanctum's token validity checks.
        if ($request->headers->has('Authorization')) {
            $bearer = $request->bearerToken();
            $token = $user->currentAccessToken();

            if (! is_string($bearer) || $bearer === '' || ! $token instanceof PersonalAccessToken) {
                return false;
            }

            $secret = $bearer;
            if (str_contains($bearer, '|')) {
                [$id, $secret] = explode('|', $bearer, 2);
                if ($id !== (string) $token->getKey()) {
                    return false;
                }
            }

            if (! hash_equals((string) $token->token, hash('sha256', $secret))) {
                return false;
            }
        }

        return true;
    }
}
