<?php

use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\PersonalAccessToken;

it('verifies an email using a valid signed link and permits harmless replay', function () {
    $user = User::factory()->unverified()->create();
    $link = URL::temporarySignedRoute('verification.verify', now()->addMinutes(30), ['id' => $user->id, 'hash' => sha1($user->email)]);
    $this->getJson($link)->assertOk()->assertJsonPath('message', 'Email verified successfully');
    $verifiedAt = $user->fresh()->email_verified_at;
    expect($verifiedAt)->not->toBeNull();
    $this->travel(1)->minutes();
    $this->getJson($link)->assertOk()->assertJsonPath('message', 'Email already verified');
    expect($user->fresh()->email_verified_at->eq($verifiedAt))->toBeTrue();
});

it('rejects invalid verification links without verifying the account', function (string $kind) {
    $user = User::factory()->unverified()->create();
    $params = ['id' => $user->id, 'hash' => sha1($user->email)];
    $link = match ($kind) {
        'unsigned' => route('verification.verify', $params),
        'expired' => URL::temporarySignedRoute('verification.verify', now()->subMinute(), $params),
        'wrong hash' => URL::temporarySignedRoute('verification.verify', now()->addMinutes(30), array_replace($params, ['hash' => sha1('wrong@example.test')])),
    };
    $this->getJson($link)->assertForbidden();
    expect($user->fresh()->email_verified_at)->toBeNull();
})->with(['unsigned', 'expired', 'wrong hash']);

it('returns the same reset-request message for existing and unknown accounts', function () {
    Notification::fake();
    $user = User::factory()->create();
    $known = $this->postJson('/api/password/forgot', ['email' => $user->email])->assertOk();
    $unknown = $this->postJson('/api/password/forgot', ['email' => 'unknown@example.test'])->assertOk();
    expect($known->json())->toBe($unknown->json());
    Notification::assertSentTo($user, ResetPasswordNotification::class);
    Notification::assertCount(1);
});

it('rate limits reset requests after five attempts from the same client', function () {
    Notification::fake();
    for ($i = 0; $i < 5; $i++) {
        $this->postJson('/api/password/forgot', ['email' => "unknown-$i@example.test"])->assertOk();
    }
    $this->postJson('/api/password/forgot', ['email' => 'unknown-final@example.test'])->assertStatus(429);
    Notification::assertNothingSent();
});

it('resets a password once and revokes all prior bearer tokens', function () {
    $user = User::factory()->create(['password' => 'old-password']);
    $oldToken = $user->createToken('old')->plainTextToken;
    $user->createToken('another');
    $token = Password::createToken($user);
    $body = ['email' => $user->email, 'token' => $token, 'password' => 'new-password-123', 'password_confirmation' => 'new-password-123'];
    $this->postJson('/api/password/reset', $body)->assertOk();
    expect(Hash::check($body['password'], $user->fresh()->password))->toBeTrue()
        ->and(PersonalAccessToken::findToken($oldToken))->toBeNull()
        ->and($user->tokens()->count())->toBe(0);
    $this->postJson('/api/password/reset', $body)->assertBadRequest();
});

it('rejects invalid or expired reset credentials without changing account or tokens', function (string $kind) {
    $user = User::factory()->create(['password' => 'old-password']);
    $other = User::factory()->create();
    $oldToken = $user->createToken('existing')->plainTextToken;
    $token = Password::createToken($kind === 'other account' ? $other : $user);
    if ($kind === 'expired') {
        $this->travel(61)->minutes();
    } elseif ($kind === 'invalid') {
        $token = 'invalid-token';
    }
    $this->postJson('/api/password/reset', ['email' => $user->email, 'token' => $token,
        'password' => 'new-password-123', 'password_confirmation' => 'new-password-123'])->assertBadRequest();
    expect(Hash::check('old-password', $user->fresh()->password))->toBeTrue()
        ->and(PersonalAccessToken::findToken($oldToken))->not->toBeNull();
})->with(['invalid', 'expired', 'other account']);
