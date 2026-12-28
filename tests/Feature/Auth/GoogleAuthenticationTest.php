<?php

use App\Enums\UserRole;
use App\Models\User;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;

function oauthProvider(array $claims = [], bool $error = false): MockHandler
{
    $raw = array_replace(['sub' => '123456789012345678901', 'name' => 'Test Customer',
        'email' => 'google@example.test', 'email_verified' => true], $claims);
    $queue = $error
        ? [new RuntimeException('synthetic-internal-diagnostic')]
        : [new Response(200, ['Content-Type' => 'application/json'], json_encode(['access_token' => 'synthetic-token', 'expires_in' => 3600])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode($raw))];
    $handler = new MockHandler($queue);
    Socialite::shouldReceive('driver')->with('google')->andReturnUsing(function () use ($handler) {
        return (new GoogleProvider(request(), 'synthetic-id', 'synthetic-secret', 'https://example.test/api/auth/google/callback'))
            ->setHttpClient(new Client(['handler' => HandlerStack::create($handler)]));
    });

    return $handler;
}

function oauthCallback(array $state = [], string $query = 'state=synthetic-state&code=synthetic-code')
{
    return test()->withSession(array_replace([
        'state' => 'synthetic-state',
        'google_oauth_started_at' => now()->timestamp,
    ], $state))->getJson('/api/auth/google/callback?'.$query);
}

it('creates a verified customer bound to a new Google subject', function () {
    oauthProvider();
    oauthCallback()->assertOk()
        ->assertJsonStructure(['access_token', 'token_type', 'user'])
        ->assertJsonMissingPath('user.password')
        ->assertJsonMissingPath('user.google_subject');
    $user = User::where('email', 'google@example.test')->sole();
    expect($user->role)->toBe(UserRole::CLIENT)
        ->and($user->google_subject)->toBe('123456789012345678901')
        ->and($user->email_verified_at)->not->toBeNull()
        ->and($user->tokens()->count())->toBe(1);
});

it('rejects a Google response without an email and issues no token', function () {
    oauthProvider(['email' => null]);
    oauthCallback()->assertBadRequest()->assertJsonMissingPath('access_token');
    expect(User::count())->toBe(0);
    $this->assertDatabaseCount('personal_access_tokens', 0);
});

it('T06 refuses to grant an existing unbound account regardless of verified claim', function (UserRole $role, bool $verified) {
    $account = User::factory()->create(['role' => $role, 'email' => 'google@example.test']);
    $original = $account->createToken('existing')->plainTextToken;
    $before = $account->fresh()->getRawOriginal();
    oauthProvider(['email_verified' => $verified]);
    oauthCallback()->assertStatus($verified ? 403 : 400)->assertJsonMissingPath('access_token');
    expect(PersonalAccessToken::findToken($original))->not->toBeNull()
        ->and($account->fresh()->getRawOriginal())->toBe($before)
        ->and($account->tokens()->count())->toBe(1)
        ->and(User::count())->toBe(1);
})->with([UserRole::SUPERADMIN, UserRole::CLIENT])->with([false, true]);

it('T06 denies missing or non-boolean verification and malformed subjects', function (array $claims) {
    oauthProvider($claims);
    oauthCallback()->assertBadRequest()->assertJsonMissingPath('access_token');
    $this->assertDatabaseCount('users', 0);
    $this->assertDatabaseCount('personal_access_tokens', 0);
})->with([[['email_verified' => null]], [['email_verified' => 'true']], [['sub' => null]], [['sub' => 'bad-subject']]]);

it('allows only the matching bound active verified client to return', function () {
    $user = User::factory()->create(['email' => 'google@example.test']);
    $user->forceFill(['google_subject' => '123456789012345678901'])->save();
    $old = $user->createToken('old')->plainTextToken;
    oauthProvider();
    $response = oauthCallback()->assertOk()->assertJsonPath('user.id', $user->id);
    expect(PersonalAccessToken::findToken($old))->toBeNull()
        ->and(PersonalAccessToken::findToken($response->json('access_token'))->tokenable_id)->toBe($user->id)
        ->and(User::count())->toBe(1);
});

it('denies a changed subject, changed email or invalid bound account without rotating tokens', function (array $state, array $claims) {
    $user = User::factory()->create(array_replace(['email' => 'google@example.test'], $state));
    $user->forceFill(['google_subject' => '123456789012345678901'])->save();
    $token = $user->createToken('original')->plainTextToken;
    $before = $user->fresh()->getRawOriginal();
    oauthProvider($claims);
    oauthCallback()->assertForbidden()->assertJsonMissingPath('access_token');
    expect($user->fresh()->getRawOriginal())->toBe($before)
        ->and(PersonalAccessToken::findToken($token))->not->toBeNull()
        ->and(User::count())->toBe(1);
})->with([
    'different subject' => [[], ['sub' => '999999']],
    'different email' => [[], ['email' => 'changed@example.test']],
    'inactive' => [['active' => false], []],
    'unverified' => [['email_verified_at' => null], []],
    'staff' => [['role' => UserRole::ADMIN], []],
]);

it('T06 never returns internal OAuth exception details to the client', function () {
    oauthProvider(error: true);
    oauthCallback()->assertBadRequest()->assertDontSee('synthetic-internal-diagnostic');
    $this->assertDatabaseCount('personal_access_tokens', 0);
});

it('rejects missing, mismatched or expired browser state without calling Google', function (array $state, string $query) {
    $handler = oauthProvider();
    oauthCallback($state, $query)->assertBadRequest()->assertJsonMissingPath('access_token');
    expect($handler->count())->toBe(2);
    $this->assertDatabaseCount('users', 0);
    $this->assertDatabaseCount('personal_access_tokens', 0);
})->with([
    'missing' => [['state' => null], 'code=synthetic-code'],
    'mismatch' => [[], 'state=wrong&code=synthetic-code'],
    'expired' => [['google_oauth_started_at' => 1], 'state=synthetic-state&code=synthetic-code'],
]);

it('consumes browser state so callback replay cannot exchange another code', function () {
    $handler = oauthProvider();
    oauthCallback()->assertOk();
    expect($handler->count())->toBe(0);
    Auth::forgetGuards();
    $this->getJson('/api/auth/google/callback?state=synthetic-state&code=synthetic-code')
        ->assertBadRequest()->assertJsonMissingPath('access_token');
    expect(User::count())->toBe(1);
    $this->assertDatabaseCount('personal_access_tokens', 1);
});

it('IR01 F05 consumes state in the same browser session with provider responses still available', function () {
    $handler = oauthProvider();
    // Leave a second complete successful exchange available; a replay must
    // not depend on an exhausted mock queue or an exception from the provider.
    $handler->append(
        new Response(200, ['Content-Type' => 'application/json'], json_encode(['access_token' => 'second-synthetic-token', 'expires_in' => 3600])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'sub' => '123456789012345678901', 'name' => 'Test Customer',
            'email' => 'google@example.test', 'email_verified' => true,
        ]))
    );
    $redirect = $this->getJson('/api/auth/google/redirect')->assertOk();
    parse_str(parse_url($redirect->json('redirect_url'), PHP_URL_QUERY), $query);
    $state = $query['state'];
    $cookieName = config('session.cookie');
    $sessionId = $redirect->getCookie($cookieName)->getValue();
    $redirect->assertSessionHas('state', $state)->assertSessionHas('google_oauth_started_at');
    expect($sessionId)->toBe(session()->getId())->and($handler->count())->toBe(4);

    $uri = '/api/auth/google/callback?'.http_build_query(['state' => $state, 'code' => 'synthetic-code']);
    $callback = $this->withCookie($cookieName, $sessionId)->withCredentials()->getJson($uri)->assertOk();
    $callback->assertSessionMissing('state')->assertSessionMissing('google_oauth_started_at');
    expect($callback->getCookie($cookieName)->getValue())->toBe($sessionId)
        ->and(session()->getId())->toBe($sessionId)
        ->and($handler->count())->toBe(2);
    $user = User::where('email', 'google@example.test')->sole();
    $before = $user->tokens()->get()->map->getRawOriginal()->all();

    Auth::forgetGuards();
    $replay = $this->withCookie($cookieName, $sessionId)->withCredentials()->getJson($uri)
        ->assertBadRequest()->assertJsonMissingPath('access_token');
    $replay->assertSessionMissing('state')->assertSessionMissing('google_oauth_started_at');
    expect($replay->getCookie($cookieName)->getValue())->toBe($sessionId)
        ->and(session()->getId())->toBe($sessionId)
        ->and($handler->count())->toBe(2)
        ->and(User::count())->toBe(1)
        ->and($user->tokens()->get()->map->getRawOriginal()->all())->toBe($before);
});

it('CP07 S01 preserves client-only Google abilities rotation and audit method', function () {
    $user = User::factory()->create(['email' => 'google@example.test', 'role' => UserRole::CLIENT]);
    $user->forceFill(['google_subject' => '123456789012345678901'])->save();
    $old = $user->createToken('old')->plainTextToken;
    oauthProvider();
    $response = oauthCallback()->assertOk()->assertJsonPath('user.id', $user->id);
    $token = PersonalAccessToken::findToken($response->json('access_token'));
    expect($token->tokenable_id)->toBe($user->id)
        ->and($token->abilities)->toBe(['reservation.create', 'reservation.read', 'profile.update'])
        ->and(PersonalAccessToken::findToken($old))->toBeNull()
        ->and($user->tokens()->count())->toBe(1);
    $event = $user->auditLogs()->where('action', 'user.login')->sole();
    expect($event->meta['method'])->toBe('google')
        ->and($event->meta['user_id'])->toBe($user->id)
        ->and($event->meta['user_name'])->toBe($user->name)
        ->and($event->meta)->toHaveKey('login_time');
});
