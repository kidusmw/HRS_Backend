<?php

use App\Models\User;
use App\Enums\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;

uses(RefreshDatabase::class);

function makeUser(string $email, UserRole $role, array $overrides = []): User {
    return User::factory()->create(array_merge([
        'name' => ucfirst($role->name) . ' User',
        'email' => $email,
        'password' => Hash::make('password123'),
        'role' => $role,
        'active' => true,
        'email_verified_at' => now(),
    ], $overrides));
}

it('permits login for each active verified role', function (UserRole $role) {
        $email = strtolower($role->name) . '@example.com';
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
