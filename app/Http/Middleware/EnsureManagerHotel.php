<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureManagerHotel
{
    public function handle(Request $request, Closure $next): Response
    {
        $manager = $request->user();

        // Null is not a tenant. Reject an assignment that changed after the
        // principal was resolved rather than silently changing request scope.
        if (! $manager || $manager->hotel_id === null
            || ! User::query()->whereKey($manager->id)
                ->where('hotel_id', $manager->hotel_id)
                ->where('role', UserRole::MANAGER->value)
                ->where('active', true)
                ->whereNotNull('email_verified_at')
                ->exists()) {
            return response()->json(['message' => 'Manager is not authorized for a hotel'], 403);
        }

        return $next($request);
    }
}
