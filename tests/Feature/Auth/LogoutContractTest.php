<?php

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;

it('IR01 F07 revokes only the supplied real bearer regardless of verification or active status', function (array $state) {
    $user = User::factory()->create($state);
    $token = $user->createToken('logout')->plainTextToken;
    $other = $user->createToken('keep')->plainTextToken;
    $this->withToken($token)->postJson('/api/logout')->assertOk();
    expect(PersonalAccessToken::findToken($token))->toBeNull()
        ->and(PersonalAccessToken::findToken($other))->not->toBeNull();
})->with([[[]], [['active' => false]], [['email_verified_at' => null]]]);

it('IR01 F07 rejects ambiguous session and bearer combinations without revoking credentials', function (string $kind) {
    $principal = User::factory()->create();
    $other = User::factory()->create();
    $own = $principal->createToken('own')->plainTextToken;
    $foreign = $other->createToken('foreign')->plainTextToken;
    $supplied = match ($kind) {
        'same' => $own,
        'different' => $foreign,
        'malformed' => 'not-a-token',
    };
    $this->actingAs($principal, 'web')->withToken($supplied)
        ->postJson('/api/logout')->assertUnauthorized();
    expect(PersonalAccessToken::findToken($own))->not->toBeNull()
        ->and(PersonalAccessToken::findToken($foreign))->not->toBeNull()
        ->and(Auth::guard('web')->id())->toBe($principal->id);
})->with(['same', 'different', 'malformed']);

it('IR01 F07 explicitly denies session-only logout without deleting tokens or pretending to end a session', function () {
    $user = User::factory()->create();
    $token = $user->createToken('keep')->plainTextToken;
    $this->actingAs($user, 'web')->postJson('/api/logout')->assertUnauthorized()
        ->assertJsonPath('message', 'Bearer token required');
    expect(PersonalAccessToken::findToken($token))->not->toBeNull()
        ->and(Auth::guard('web')->id())->toBe($user->id);
});

it('IR01 F07 denies unauthenticated logout', function () {
    $this->postJson('/api/logout')->assertUnauthorized();
});
