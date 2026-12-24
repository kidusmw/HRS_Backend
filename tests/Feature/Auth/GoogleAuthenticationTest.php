<?php

use App\Enums\UserRole;
use App\Models\User;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as GoogleUser;

it('creates a customer account for a new Google identity', function () {
    $google = (new GoogleUser())->map(['id' => 'test-google-id', 'name' => 'Test Customer', 'email' => 'google@example.test']);
    Socialite::shouldReceive('driver')->with('google')->once()->andReturnSelf();
    Socialite::shouldReceive('stateless')->once()->andReturnSelf();
    Socialite::shouldReceive('user')->once()->andReturn($google);
    $this->getJson('/api/auth/google/callback')->assertOk()
        ->assertJsonStructure(['access_token', 'token_type', 'user'])
        ->assertJsonMissingPath('user.password');
    $user = User::where('email', 'google@example.test')->sole();
    expect($user->role)->toBe(UserRole::CLIENT)->and($user->tokens()->count())->toBe(1);
});

it('rejects a Google response without an email and issues no token', function () {
    $google = (new GoogleUser())->map(['id' => 'test-google-id', 'name' => 'Test Customer', 'email' => null]);
    Socialite::shouldReceive('driver')->with('google')->once()->andReturnSelf();
    Socialite::shouldReceive('stateless')->once()->andReturnSelf();
    Socialite::shouldReceive('user')->once()->andReturn($google);
    $this->getJson('/api/auth/google/callback')->assertBadRequest();
    expect(User::count())->toBe(0);
    $this->assertDatabaseCount('personal_access_tokens', 0);
});
