<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

class RoleMiddleware
{
    public function handle(Request $request, Closure $next, ...$allowedRoles): Response
    {
        // auth:sanctum is the only authority for the authenticated principal.
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        // Sanctum can prefer a session over a supplied bearer token. Reject
        // credentials that were not used to authenticate this request; never
        // resolve a second principal or bypass Sanctum's token validity checks.
        if ($request->headers->has('Authorization')) {
            $bearer = $request->bearerToken();
            $token = $user->currentAccessToken();

            if (! is_string($bearer) || $bearer === '' || ! $token instanceof PersonalAccessToken) {
                return response()->json(['message' => 'Unauthenticated'], 401);
            }

            $secret = $bearer;
            if (str_contains($bearer, '|')) {
                [$id, $secret] = explode('|', $bearer, 2);
                if ($id !== (string) $token->getKey()) {
                    return response()->json(['message' => 'Unauthenticated'], 401);
                }
            }

            if (! hash_equals((string) $token->token, hash('sha256', $secret))) {
                return response()->json(['message' => 'Unauthenticated'], 401);
            }
        }

        if (! $user->active) {
            return response()->json(['message' => 'User account is inactive'], 403);
        }

        if (is_null($user->email_verified_at)) {
            return response()->json(['message' => 'Email not verified'], 403);
        }

        $normalizedAllowed = array_map(static fn ($role) => strtolower((string) $role), $allowedRoles);

        try {
            $role = $user->role;
            if (! $role instanceof UserRole || ! in_array($role->value, $normalizedAllowed, true)) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
        } catch (\Throwable $e) {
            return response()->json(['message' => 'Authorization failed'], 403);
        }

        return $next($request);
    }
}
