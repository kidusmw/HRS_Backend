<?php

use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;

it('returns the provider redirect with browser-bound state and creates no account or token', function () {
    Socialite::shouldReceive('driver')->with('google')->once()->andReturnUsing(fn () =>
        new GoogleProvider(request(), 'synthetic-id', 'synthetic-secret', 'https://example.test/api/auth/google/callback'));
    $response = $this->getJson('/api/auth/google/redirect')->assertOk();
    $url = $response->json('redirect_url');
    parse_str(parse_url($url, PHP_URL_QUERY), $query);
    expect($query['state'] ?? null)->toBeString()->not->toBeEmpty();
    $response->assertSessionHas('state', $query['state'])
        ->assertSessionHas('google_oauth_started_at');
    $this->assertDatabaseCount('users', 0);
    $this->assertDatabaseCount('personal_access_tokens', 0);
});
