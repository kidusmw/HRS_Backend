<?php

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;

uses(RefreshDatabase::class);

function makeUser(string $email, UserRole $role, array $overrides = []): User
{
    return User::factory()->create(array_merge([
        'name' => ucfirst($role->name).' User',
        'email' => $email,
        'password' => Hash::make('password123'),
        'role' => $role,
        'active' => true,
        'email_verified_at' => now(),
    ], $overrides));
}

it('permits login for each active verified role', function (UserRole $role) {
    $email = strtolower($role->name).'@example.com';
    $user = makeUser($email, $role);

    $res = $this->postJson('/api/login', [
        'email' => $email,
        'password' => 'password123',
    ]);

    $res->assertOk();
    $res->assertJsonPath('message', 'Login successful');
    $res->assertJsonStructure(['access_token', 'token_type', 'user'])
        ->assertJsonPath('user.id', $user->id)
        ->assertJsonMissingPath('user.password');
    expect(PersonalAccessToken::findToken($res->json('access_token'))->tokenable_id)->toBe($user->id);
})->with(UserRole::cases());

it('inactive_user_cannot_login', function () {
    $user = makeUser('inactive@example.com', UserRole::CLIENT, ['active' => false]);

    $res = $this->postJson('/api/login', [
        'email' => $user->email,
        'password' => 'password123',
    ]);

    $res->assertForbidden();
    $res->assertJsonPath('message', 'User account is inactive');
});

it('unverified_user_cannot_login', function () {
    $user = makeUser('unverified@example.com', UserRole::CLIENT, ['email_verified_at' => null]);

    $res = $this->postJson('/api/login', [
        'email' => $user->email,
        'password' => 'password123',
    ]);

    $res->assertForbidden();
    $res->assertJsonPath('message', 'Email not verified');
});

it('rejects incorrect credentials without issuing a token', function () {
    $user = makeUser('wrong@example.com', UserRole::CLIENT);
    $this->postJson('/api/login', ['email' => $user->email, 'password' => 'incorrect'])
        ->assertUnauthorized()->assertJsonPath('message', 'Invalid credentials');
    expect($user->tokens()->count())->toBe(0);
});

it('rotates existing access tokens on login', function () {
    $user = makeUser('rotate@example.com', UserRole::CLIENT);
    $old = $user->createToken('old')->plainTextToken;
    $new = $this->postJson('/api/login', ['email' => $user->email, 'password' => 'password123'])
        ->assertOk()->json('access_token');
    expect(PersonalAccessToken::findToken($old))->toBeNull();
    expect(PersonalAccessToken::findToken($new))->not->toBeNull();
    expect($user->tokens()->count())->toBe(1);
});

it('CP07 S01 preserves exact role abilities token rotation and login audit on password login', function (UserRole $role, array $abilities) {
    $user = makeUser('cp07-'.strtolower($role->name).'@example.test', $role);
    $old = $user->createToken('old')->plainTextToken;
    $response = $this->postJson('/api/login', ['email' => $user->email, 'password' => 'password123'])->assertOk();
    $token = PersonalAccessToken::findToken($response->json('access_token'));
    expect($token->tokenable_id)->toBe($user->id)
        ->and($token->abilities)->toBe($abilities)
        ->and(PersonalAccessToken::findToken($old))->toBeNull()
        ->and($user->tokens()->count())->toBe(1);
    $event = $user->auditLogs()->where('action', 'user.login')->sole();
    expect($event->meta['user_id'])->toBe($user->id)
        ->and($event->meta['user_name'])->toBe($user->name)
        ->and($event->meta)->toHaveKey('login_time')
        ->and($event->meta)->not->toHaveKey('method');
})->with([
    [UserRole::SUPERADMIN, ['*']],
    [UserRole::ADMIN, ['user.create', 'user.read', 'user.update', 'user.deactivate', 'staff.manage', 'reservation.manage', 'room.manage']],
    [UserRole::MANAGER, ['reservation.manage', 'reservation.read', 'room.manage', 'report.read']],
    [UserRole::RECEPTIONIST, ['reservation.create', 'reservation.read', 'reservation.update', 'checkin.process', 'checkout.process']],
    [UserRole::CLIENT, ['reservation.create', 'reservation.read', 'profile.update']],
]);
