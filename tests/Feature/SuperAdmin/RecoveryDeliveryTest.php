<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Laravel\Sanctum\PersonalAccessToken;

it('IR01 F06 preserves committed revocation and audit after recovery notification transport fails', function () {
    $actor = User::factory()->create(['role' => UserRole::SUPERADMIN]);
    $target = User::factory()->create(['password' => 'old-password-123']);
    $actorToken = $actor->createToken('admin')->plainTextToken;
    $targetToken = $target->createToken('target')->plainTextToken;
    $oldRecovery = Password::createToken($target);
    $attempts = 0;
    $attemptedToken = null;
    Event::listen(NotificationSending::class, function (NotificationSending $event) use ($target, &$attempts, &$attemptedToken) {
        if ($event->notifiable->id === $target->id && $event->notification instanceof ResetPasswordNotification) {
            $attempts++;
            $attemptedToken = $event->notification->token;
            throw new RuntimeException('Synthetic IR01 private mail transport diagnostic');
        }
    });

    $response = $this->withToken($actorToken)->postJson("/api/super_admin/users/{$target->id}/reset-password")
        ->assertStatus(503)
        ->assertJsonPath('message', 'Previous credentials invalidated. Recovery email delivery failed; use password recovery or retry.')
        ->assertDontSee('Synthetic IR01 private mail transport diagnostic');
    expect($attempts)->toBe(1)
        ->and($attemptedToken)->toBeString()->not->toBeEmpty()
        ->and(Hash::check('old-password-123', $target->fresh()->password))->toBeFalse()
        ->and(PersonalAccessToken::findToken($targetToken))->toBeNull()
        ->and(PersonalAccessToken::findToken($actorToken))->not->toBeNull()
        ->and(Password::tokenExists($target, $oldRecovery))->toBeFalse()
        ->and(Password::tokenExists($target, $attemptedToken))->toBeTrue();
    $response->assertDontSee($attemptedToken);
    $audit = AuditLog::where('action', 'user.password_reset')->sole();
    expect($audit->user_id)->toBe($actor->id)
        ->and($audit->meta['user_id'])->toBe($target->id)
        ->and($audit->getRawOriginal('meta'))->not->toContain($attemptedToken);

    Auth::forgetGuards();
    $this->withToken($targetToken)->getJson('/api/profile')->assertUnauthorized();
    $this->travel(61)->seconds();
    Notification::fake();
    $this->postJson('/api/password/forgot', ['email' => $target->email])->assertOk();
    $retry = Notification::sent($target, ResetPasswordNotification::class)->sole();
    expect(Password::tokenExists($target, $attemptedToken))->toBeFalse()
        ->and(Password::tokenExists($target, $retry->token))->toBeTrue();
    $body = ['email' => $target->email, 'token' => $retry->token,
        'password' => 'recovered-password-123', 'password_confirmation' => 'recovered-password-123'];
    $this->postJson('/api/password/reset', $body)->assertOk();
    expect(Hash::check('recovered-password-123', $target->fresh()->password))->toBeTrue();
    $this->postJson('/api/password/reset', $body)->assertBadRequest();
});

it('IR01 F06 builds the recovery URL from cached application configuration', function () {
    config(['app.frontend_base_url' => 'https://recovery.example.test/']);
    $user = User::factory()->create();
    $notification = new ResetPasswordNotification('synthetic-recovery-token');
    $url = $notification->toMail($user)->actionUrl;
    expect(parse_url($url, PHP_URL_SCHEME))->toBe('https')
        ->and(parse_url($url, PHP_URL_HOST))->toBe('recovery.example.test')
        ->and(parse_url($url, PHP_URL_PATH))->toBe('/reset-password');
    parse_str(parse_url($url, PHP_URL_QUERY), $query);
    expect($query)->toBe(['token' => 'synthetic-recovery-token', 'email' => $user->email]);
});
