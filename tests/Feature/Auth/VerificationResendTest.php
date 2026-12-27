<?php

use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;

it('SE-02 returns a generic retry response and sends only for the eligible account', function () {
    Notification::fake();
    $password = 'synthetic-password-123';
    $eligible = User::factory()->unverified()->create(['password' => $password]);
    $verified = User::factory()->create(['password' => $password]);
    $inactive = User::factory()->unverified()->create(['password' => $password, 'active' => false]);
    $before = User::orderBy('id')->get()->map->getRawOriginal()->all();
    $uri = '/api/email/verification-notification';
    $expected = $this->postJson($uri, ['email' => 'unknown@example.test', 'password' => $password])->assertOk()->json();

    foreach ([[$eligible, 'wrong-password'], [$verified, $password], [$inactive, $password]] as [$user, $provided]) {
        expect($this->postJson($uri, ['email' => $user->email, 'password' => $provided])->assertOk()->json())->toBe($expected);
    }
    Notification::assertNothingSent();

    expect($this->postJson($uri, ['email' => $eligible->email, 'password' => $password])->assertOk()->json())->toBe($expected);
    Notification::assertSentToTimes($eligible, VerifyEmail::class, 1);
    Notification::assertCount(1);
    expect(User::orderBy('id')->get()->map->getRawOriginal()->all())->toBe($before)
        ->and($eligible->tokens()->count())->toBe(0);
});

it('SE-02 rate limits verification retry by account even with varied email case', function () {
    Notification::fake();
    $user = User::factory()->unverified()->create(['email' => 'limited@example.test', 'password' => 'synthetic-password-123']);
    for ($i = 0; $i < 5; $i++) {
        $this->postJson('/api/email/verification-notification', ['email' => $user->email, 'password' => 'synthetic-password-123'])->assertOk();
    }
    $this->postJson('/api/email/verification-notification', ['email' => strtoupper($user->email), 'password' => 'synthetic-password-123'])->assertStatus(429);
    Notification::assertCount(5);
    $this->travel(61)->seconds();
    $this->postJson('/api/email/verification-notification', ['email' => $user->email, 'password' => 'synthetic-password-123'])->assertOk();
    Notification::assertCount(6);
});

it('SE-02 rate limits attempts for different accounts from one IP', function () {
    Notification::fake();
    for ($i = 0; $i < 10; $i++) {
        $this->postJson('/api/email/verification-notification', ['email' => "unknown-$i@example.test", 'password' => 'synthetic-password-123'])->assertOk();
    }
    $this->postJson('/api/email/verification-notification', ['email' => 'unknown-final@example.test', 'password' => 'synthetic-password-123'])->assertStatus(429);
    Notification::assertNothingSent();
});

it('SE-02 preserves the generic response and account state if retry delivery itself fails', function () {
    $user = User::factory()->unverified()->create(['password' => 'synthetic-password-123']);
    $before = $user->fresh()->getRawOriginal();
    $attempts = 0;
    Event::listen(NotificationSending::class, function (NotificationSending $event) use (&$attempts) {
        if ($event->notification instanceof VerifyEmail) {
            $attempts++;
            throw new RuntimeException('Synthetic retry transport failure');
        }
    });

    $uri = '/api/email/verification-notification';
    $expected = $this->postJson($uri, ['email' => 'unknown@example.test', 'password' => 'synthetic-password-123'])->assertOk()->json();
    expect($this->postJson($uri, ['email' => $user->email, 'password' => 'synthetic-password-123'])->assertOk()->json())->toBe($expected)
        ->and($attempts)->toBe(1)
        ->and($user->fresh()->getRawOriginal())->toBe($before)
        ->and($user->tokens()->count())->toBe(0);
});
