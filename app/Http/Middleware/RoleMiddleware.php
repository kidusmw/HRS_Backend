<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RoleMiddleware
{
    public function __construct(private readonly EnsureVerifiedAccount $account)
    {
    }

    public function handle(Request $request, Closure $next, ...$allowedRoles): Response
    {
        return $this->account->handle($request, function (Request $request) use ($next, $allowedRoles): Response {
            $user = $request->user();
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
        });
    }
}
