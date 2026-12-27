<?php

namespace App\Http\Controllers\Api\Auth;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\VerificationDelivery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RegisterController extends Controller
{
    /**
     * Public registration for customers only
     *
     * @return JsonResponse
     */
    public function register(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'password' => 'required|string|min:8|confirmed',
            'phoneNumber' => 'required|string|regex:/^\+[1-9]\d{1,14}$/|unique:users,phone_number',
        ],
            // Validation messages
            [
                'phoneNumber.required' => 'Phone number is required',
                'phoneNumber.regex' => 'Phone number must be in E.164 format (e.g., +251912345678)',
                'phoneNumber.unique' => 'Phone number is already in use.',
            ]);

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => $request->password,
            'phone_number' => $request->phoneNumber,
            'role' => UserRole::CLIENT,
        ]);

        // Delivery failure must not undo the committed unverified account.
        VerificationDelivery::requireSent($user);

        return response()->json([
            'message' => 'User registered successfully',
            'user' => $user,
        ], 201);
    }
}
