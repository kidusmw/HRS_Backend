<?php

use App\Enums\UserRole;
use App\Models\User;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as GoogleUser;
use Laravel\Sanctum\PersonalAccessToken;

it('T06 does not grant an existing privileged account to an unverified external identity', function () {
    $account = User::factory()->create(['role' => UserRole::SUPERADMIN, 'email' => 'owner@example.test']);
    $original = $account->createToken('existing')->plainTextToken;
    $google = (new GoogleUser())->setRaw(['sub' => 'unbound-subject', 'email' => $account->email, 'email_verified' => false, 'verified_email' => false])
        ->map(['id' => 'unbound-subject', 'name' => 'Unverified', 'email' => $account->email]);
    Socialite::shouldReceive('driver')->with('google')->once()->andReturnSelf();
    Socialite::shouldReceive('stateless')->andReturnSelf();
    Socialite::shouldReceive('user')->once()->andReturn($google);
    $response = $this->getJson('/api/auth/google/callback');
    expect($response->status())->toBeIn([400, 401, 403, 422]);
    $response->assertJsonMissingPath('access_token');
    expect(PersonalAccessToken::findToken($original))->not->toBeNull()
        ->and($account->fresh()->tokens()->count())->toBe(1);
});

it('T06 never returns internal OAuth exception details to the client', function () {
    Socialite::shouldReceive('driver')->with('google')->once()->andReturnSelf();
    Socialite::shouldReceive('stateless')->andReturnSelf();
    Socialite::shouldReceive('user')->once()->andThrow(new RuntimeException('synthetic-internal-diagnostic'));
    $this->getJson('/api/auth/google/callback')->assertBadRequest()
        ->assertDontSee('synthetic-internal-diagnostic');
    $this->assertDatabaseCount('personal_access_tokens', 0);
});
