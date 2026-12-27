<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Controller;
use App\Support\AuthenticatedCredential;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

class LogoutController extends Controller
{
    public function logout(Request $request)
    {
        if (! AuthenticatedCredential::matches($request)) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        // This API revokes bearer credentials only; it does not establish or
        // terminate a web session. Unverified and inactive users may revoke.
        $token = $request->user()->currentAccessToken();
        if (! $request->bearerToken() || ! $token instanceof PersonalAccessToken) {
            return response()->json(['message' => 'Bearer token required'], 401);
        }

        $token->delete();

        return response()->json(['message' => 'Logged out successfully']);
    }
}
