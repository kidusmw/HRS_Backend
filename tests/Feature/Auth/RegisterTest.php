<?php

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

function register(array $overrides = []): TestResponse
{
    $payload = array_merge([
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
        'phoneNumber' => '+251911000010',
    ], $overrides);

    return test()->postJson('/api/register', $payload);
}

it('customer_can_register_but_staff_cannot', function () {
    Notification::fake();
    // Customer can register publicly
    $res = register();
    $res->assertCreated();
    $res->assertJsonPath('message', 'User registered successfully');
    $this->assertDatabaseHas('users', [
        'email' => 'test@example.com',
    ]);

    // Attempt to override role should be ignored, user must still be customer
    $res2 = register([
        'email' => 'elevate@example.com',
        'phoneNumber' => '+251911000011',
        'role' => 'admin', // should be ignored by controller
    ]);
    $res2->assertCreated();
    $user = User::where('email', 'elevate@example.com')->first();
    expect($user)->not()->toBeNull();
    // Enum will be serialized server-side, but we assert DB role remains client
    expect($user->role)->toBe(UserRole::CLIENT);
    expect(Hash::check('password123', $user->password))->toBeTrue();
    expect($user->email_verified_at)->toBeNull();
    Notification::assertSentTo($user, VerifyEmail::class);
    $res2->assertJsonMissingPath('user.password');
});

it('rejects invalid registration without creating a user', function (array $overrides, string $field) {
    Notification::fake();
    register($overrides)->assertUnprocessable()->assertJsonValidationErrors([$field]);
    expect(User::count())->toBe(0);
    Notification::assertNothingSent();
})->with([
    'missing phone' => [['phoneNumber' => null], 'phoneNumber'],
    'invalid phone' => [['phoneNumber' => '0911000010'], 'phoneNumber'],
    'mismatched confirmation' => [['password_confirmation' => 'different'], 'password'],
    'invalid email' => [['email' => 'not-an-email'], 'email'],
]);

it('rejects a duplicate registration phone', function () {
    Notification::fake();
    register()->assertCreated();
    register(['email' => 'different@example.com'])
        ->assertUnprocessable()->assertJsonValidationErrors(['phoneNumber']);
    expect(User::count())->toBe(1);
});
