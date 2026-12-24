<?php

use Illuminate\Http\RedirectResponse;
use Laravel\Socialite\Facades\Socialite;

it('returns the configured provider redirect without creating an account or token', function () {
    $url = 'https://accounts.example.test/oauth/authorize?client_id=synthetic';
    Socialite::shouldReceive('driver')->with('google')->once()->andReturnSelf();
    Socialite::shouldReceive('stateless')->once()->andReturnSelf();
    Socialite::shouldReceive('redirect')->once()->andReturn(new RedirectResponse($url));
    $this->getJson('/api/auth/google/redirect')->assertOk()->assertExactJson(['redirect_url' => $url]);
    $this->assertDatabaseCount('users', 0);
    $this->assertDatabaseCount('personal_access_tokens', 0);
});
