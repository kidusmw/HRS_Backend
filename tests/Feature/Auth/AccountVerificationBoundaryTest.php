<?php

use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\PersonalAccessToken;

it('T07 does not issue an access token before email verification', function () {
    Notification::fake();

    $response = $this->postJson('/api/register', [
        'name' => 'Verification Test',
        'email' => 'verify-boundary@example.test',
        'phoneNumber' => '+251911000097',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ])->assertCreated();
    $user = User::where('email', 'verify-boundary@example.test')->sole();

    expect($user->email_verified_at)->toBeNull();
    Notification::assertSentTo($user, VerifyEmail::class);
    expect($user->tokens()->count())->toBe(0);
    $response->assertJsonMissingPath('access_token');
});

it('T07 permits signed verification followed by normal login and profile access', function () {
    $user = User::factory()->unverified()->create(['password' => 'password123']);
    $credentials = ['email' => $user->email, 'password' => 'password123'];

    $this->postJson('/api/login', $credentials)->assertForbidden();
    $link = URL::temporarySignedRoute('verification.verify', now()->addMinutes(30), [
        'id' => $user->id, 'hash' => sha1($user->email),
    ]);
    $this->getJson($link)->assertOk();
    expect($user->fresh()->email_verified_at)->not->toBeNull();

    $response = $this->postJson('/api/login', $credentials)->assertOk();
    Auth::forgetGuards();
    $this->withToken($response->json('access_token'))->getJson('/api/profile')
        ->assertOk()->assertJsonPath('data.id', $user->id);
});

it('T07 denies existing bearer credentials of inactive or unverified accounts at protected routes', function (array $state, string $method, string $uri, array $payload) {
    $user = User::factory()->create(array_replace(['password' => 'password123'], $state));
    $token = $user->createToken('legacy')->plainTextToken;
    $before = $user->fresh()->getRawOriginal();

    $response = $this->withToken($token)->json($method, $uri, $payload);

    expect($user->fresh()->getRawOriginal())->toBe($before);
    $this->assertDatabaseCount('reservations', 0);
    $this->assertDatabaseCount('payments', 0);
    $response->assertForbidden()->assertJsonPath('message', ($state['active'] ?? true)
        ? 'Email not verified' : 'User account is inactive');
})->with([
    'unverified' => [['email_verified_at' => null]],
    'inactive' => [['active' => false]],
])->with([
    'profile read' => ['GET', '/api/profile', []],
    'profile update' => ['PUT', '/api/profile', ['name' => 'Forbidden Name Change']],
    'password update' => ['PUT', '/api/profile/password', ['current_password' => 'password123', 'password' => 'new-password-123', 'password_confirmation' => 'new-password-123']],
    'reservation read' => ['GET', '/api/customer/reservations', []],
    'reservation intent' => ['POST', '/api/customer/reservation-intents', []],
    'payment status' => ['GET', '/api/customer/payments/status', []],
    'payment refund' => ['POST', '/api/customer/payments/999999/refund', []],
    'review read' => ['GET', '/api/customer/reviews/mine', []],
    'review create' => ['POST', '/api/customer/reviews', []],
]);

it('T07 preserves access for an active verified customer with a real bearer', function () {
    $user = User::factory()->create();
    $token = $user->createToken('verified')->plainTextToken;
    $this->withToken($token)->getJson('/api/customer/reservations')->assertOk()
        ->assertJsonPath('data', []);
});

it('T07 permits an unverified account to revoke its own legacy token', function () {
    $user = User::factory()->unverified()->create();
    $token = $user->createToken('legacy')->plainTextToken;
    $this->withToken($token)->postJson('/api/logout')->assertOk();
    expect(PersonalAccessToken::findToken($token))->toBeNull();
});

it('T07 rejects a valid password-change payload before mutating an inactive or unverified account', function (array $state) {
    $user = User::factory()->create(array_replace(['password' => 'password123'], $state));
    $token = $user->createToken('legacy')->plainTextToken;
    $before = $user->fresh()->getRawOriginal();

    $this->withToken($token)->putJson('/api/profile/password', [
        'currentPassword' => 'password123',
        'newPassword' => 'new-password-123',
        'confirmPassword' => 'new-password-123',
    ])->assertForbidden();

    expect($user->fresh()->getRawOriginal())->toBe($before);
})->with([[['active' => false]], [['email_verified_at' => null]]]);
