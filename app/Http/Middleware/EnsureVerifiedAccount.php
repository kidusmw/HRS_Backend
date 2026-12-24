<?php

namespace App\Http\Middleware;

use App\Support\AuthenticatedCredential;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureVerifiedAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! AuthenticatedCredential::matches($request)) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        $user = $request->user();

        if (! $user->active) {
            return response()->json(['message' => 'User account is inactive'], 403);
        }

        if (is_null($user->email_verified_at)) {
            return response()->json(['message' => 'Email not verified'], 403);
        }

        return $next($request);
    }
}
