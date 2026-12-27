<?php

namespace App\Http\Controllers\Api\Auth;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;

class LoginController extends Controller
{
    public function login(Request $request)
    {
        $request->validate([
            'email' => 'required|string|email',
            'password' => 'required|string',
        ]);

        // Serialize password validation and token issuance with credential mutations.
        return DB::transaction(function () use ($request) {
            $user = User::where('email', $request->email)->lockForUpdate()->first();

            if (! $user || ! Hash::check($request->password, $user->password)) {
                return response()->json(['message' => 'Invalid credentials'], 401);
            }

            if (! $user->active) {
                return response()->json(['message' => 'User account is inactive'], 403);
            }

            // Enforce email verification prior to issuing tokens (prevents token use before verification)
            if (method_exists($user, 'hasVerifiedEmail')) {
                if (! $user->hasVerifiedEmail()) {
                    return response()->json(['message' => 'Email not verified'], 403);
                }
            } else {
                if (is_null($user->email_verified_at)) {
                    return response()->json(['message' => 'Email not verified'], 403);
                }
            }

            // Optional: rotate tokens on each login to reduce token reuse risk
            // (Deletes existing tokens for this user so a fresh token with accurate abilities is used)
            $user->tokens()->delete();

            // Map granular abilities by role; avoid using role names as abilities
            // Keep it simple and explicit for maintainability
            $abilities = [];
            switch ($user->role) {
                case UserRole::SUPERADMIN:
                    $abilities = ['*']; // Full access; middleware still enforces DB role
                    break;
                case UserRole::ADMIN:
                    $abilities = [
                        'user.create', 'user.read', 'user.update', 'user.deactivate',
                        'staff.manage', 'reservation.manage', 'room.manage',
                    ];
                    break;
                case UserRole::MANAGER:
                    $abilities = [
                        'reservation.manage', 'reservation.read', 'room.manage', 'report.read',
                    ];
                    break;
                case UserRole::RECEPTIONIST:
                    $abilities = [
                        'reservation.create', 'reservation.read', 'reservation.update',
                        'checkin.process', 'checkout.process',
                    ];
                    break;
                case UserRole::CLIENT:
                default:
                    $abilities = ['reservation.create', 'reservation.read', 'profile.update'];
                    break;
            }

            // Create a new personal access token for the user with granular abilities
            $token = $user->createToken('auth_token', $abilities)->plainTextToken;

            // Log login action for attendance tracking
            AuditLogger::log('user.login', $user, $user->hotel_id, [
                'user_id' => $user->id,
                'user_name' => $user->name,
                'login_time' => now()->toIso8601String(),
            ]);

            return response()->json([
                'message' => 'Login successful',
                'user' => $user,
                'access_token' => $token,
                'token_type' => 'Bearer',
            ]);
        });
    }

    public function redirectToGoogle(Request $request)
    {
        $redirectUrl = Socialite::driver('google')->redirect()->getTargetUrl();
        $request->session()->put('google_oauth_started_at', now()->timestamp);

        return response()->json([
            'redirect_url' => $redirectUrl,
        ])->header('Cache-Control', 'no-store');
    }

    public function handleGoogleCallback(Request $request)
    {
        try {
            $startedAt = $request->session()->pull('google_oauth_started_at');

            if (! is_int($startedAt) || $startedAt > now()->timestamp
                || $startedAt < now()->subMinutes(10)->timestamp) {
                $request->session()->forget('state');

                return response()->json(['message' => 'Google authentication failed'], 400);
            }

            // Socialite validates and consumes the browser session's OAuth state.
            $googleUser = Socialite::driver('google')->user();
            $raw = $googleUser->getRaw();
            $subject = $googleUser->getId();
            $email = $googleUser->getEmail();

            if (! is_string($subject) || ! preg_match('/^[0-9]{1,255}$/D', $subject)
                || ! is_string($email) || strlen($email) > 255
                || ! filter_var($email, FILTER_VALIDATE_EMAIL)
                || ($raw['email_verified'] ?? null) !== true
                || (isset($raw['verified_email']) && $raw['verified_email'] !== true)) {
                return response()->json(['message' => 'Google authentication failed'], 400);
            }

            return DB::transaction(function () use ($googleUser, $subject, $email) {
                $user = User::where('google_subject', $subject)->lockForUpdate()->first();

                if ($user) {
                    // No privilege escalation or silent account email updates.
                    if ($user->role !== UserRole::CLIENT || ! $user->active
                        || is_null($user->email_verified_at)
                        || strcasecmp($user->email, $email) !== 0) {
                        return response()->json(['message' => 'Google authentication failed'], 403);
                    }
                } else {
                    // Existing password/staff/legacy OAuth accounts require explicit
                    // linking or recovery; verified contact email is not a binding.
                    if (User::whereRaw('LOWER(email) = ?', [strtolower($email)])->exists()) {
                        return response()->json(['message' => 'Google authentication failed'], 403);
                    }

                    $user = new User([
                        'name' => Str::limit($googleUser->getName() ?: $googleUser->getNickname() ?: 'Google User', 255, ''),
                        'email' => $email,
                        'password' => Str::random(32),
                        'phone_number' => null,
                        'role' => UserRole::CLIENT,
                        'email_verified_at' => now(),
                        'active' => true,
                    ]);
                    $user->forceFill(['google_subject' => $subject])->save();
                }

                $user->tokens()->delete();
                $token = $user->createToken('auth_token', [
                    'reservation.create', 'reservation.read', 'profile.update',
                ])->plainTextToken;

                AuditLogger::log('user.login', $user, $user->hotel_id, [
                    'user_id' => $user->id,
                    'user_name' => $user->name,
                    'login_time' => now()->toIso8601String(),
                    'method' => 'google',
                ]);

                return response()->json([
                    'message' => 'Google authentication successful',
                    'user' => $user,
                    'access_token' => $token,
                    'token_type' => 'Bearer',
                ])->header('Cache-Control', 'no-store');
            });
        } catch (\Throwable $e) {
            return response()->json(['message' => 'Google authentication failed'], 400);
        }
    }
}
