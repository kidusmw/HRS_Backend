<?php

use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;

it('S5 uses the configured frontend origin for all browser verification results', function (string $kind, string $result) {
    $frontend = 'https://cached-frontend.example.test';
    if (getenv('HRS_CACHED_CONFIG_TEST') === '1') {
        expect(app()->configurationIsCached())->toBeTrue()
            ->and(config('app.frontend_base_url'))->toBe($frontend.'/');
    } else {
        config(['app.frontend_base_url' => $frontend.'/']);
    }

    $user = $kind === 'already verified' ? User::factory()->create() : User::factory()->unverified()->create();
    $params = ['id' => $user->id, 'hash' => sha1($user->email)];
    $link = match ($kind) {
        'unsigned' => route('verification.verify', $params),
        'expired' => URL::temporarySignedRoute('verification.verify', now()->subMinute(), $params),
        'unknown' => URL::temporarySignedRoute('verification.verify', now()->addMinutes(30), array_replace($params, ['id' => $user->id + 100000])),
        'wrong hash' => URL::temporarySignedRoute('verification.verify', now()->addMinutes(30), array_replace($params, ['hash' => sha1('wrong@example.test')])),
        default => URL::temporarySignedRoute('verification.verify', now()->addMinutes(30), $params),
    };
    $before = $user->fresh()->getRawOriginal();
    $this->get($link)->assertRedirect($frontend.'/verify?'.$result);
    if ($kind === 'valid') {
        expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
    } else {
        expect($user->fresh()->getRawOriginal())->toBe($before);
    }
})->with([
    ['unsigned', 'error=invalid_link'],
    ['expired', 'error=invalid_link'],
    ['unknown', 'error=user_not_found'],
    ['wrong hash', 'error=invalid_hash'],
    ['already verified', 'success=already_verified'],
    ['valid', 'success=verified'],
]);

it('S6 applies the configured response floor to recovery attempts without changing generic results', function (string $endpoint) {
    config(['app.recovery_response_floor_us' => 400000]);
    Notification::fake();
    $password = 'synthetic-password';
    $user = User::factory()->unverified()->create(['password' => $password]);

    $send = function (string $email) use ($endpoint, $password) {
        $body = match ($endpoint) {
            '/api/password/forgot' => ['email' => $email],
            '/api/password/reset' => [
                'email' => $email, 'token' => 'invalid-synthetic-token', 'password' => 'replacement-password',
                'password_confirmation' => 'replacement-password',
            ],
            default => ['email' => $email, 'password' => $password],
        };
        $start = hrtime(true);
        $response = $this->postJson($endpoint, $body);
        $elapsed = hrtime(true) - $start;
        $response->assertStatus($endpoint === '/api/password/reset' ? 400 : 200);
        // Only a lower bound: allow timer resolution, never assert equal latency.
        expect($elapsed)->toBeGreaterThanOrEqual(390000000);

        return $response->json();
    };

    $unknown = $send('missing-recovery@example.test');
    expect($send($user->email))->toBe($unknown);
    if ($endpoint === '/api/password/forgot') {
        Notification::assertSentToTimes($user, ResetPasswordNotification::class, 1);
    } elseif ($endpoint === '/api/email/verification-notification') {
        Notification::assertSentToTimes($user, VerifyEmail::class, 1);
    } else {
        Notification::assertNothingSent();
    }
    expect($user->fresh()->tokens()->count())->toBe(0);
})->with(['/api/password/forgot', '/api/password/reset', '/api/email/verification-notification']);
