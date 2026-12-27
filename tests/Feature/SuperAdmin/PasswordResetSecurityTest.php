<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\PasswordResetByAdminNotification;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Laravel\Sanctum\PersonalAccessToken;

beforeEach(function () {
    Notification::fake();
    $this->actor = User::factory()->create(['role' => UserRole::SUPERADMIN]);
    $this->target = User::factory()->create(['password' => 'old-password']);
    $this->actorToken = $this->actor->createToken('actor')->plainTextToken;
    $this->targetToken = $this->target->createToken('target')->plainTextToken;
    $this->target->createToken('second-target');
    $this->endpoint = "/api/super_admin/users/{$this->target->id}/reset-password";
});

it('T09 invalidates old target credentials without revoking another account', function () {
    $oldReset = Password::createToken($this->target);
    $this->withToken($this->actorToken)->postJson($this->endpoint)->assertOk();
    expect(Hash::check('old-password', $this->target->fresh()->password))->toBeFalse()
        ->and($this->target->tokens()->count())->toBe(0)
        ->and(PersonalAccessToken::findToken($this->actorToken))->not->toBeNull()
        ->and(Password::tokenExists($this->target, $oldReset))->toBeFalse();

    Auth::forgetGuards();
    $this->withToken($this->targetToken)->getJson('/api/profile')->assertUnauthorized();
});

it('T09 sends a one-time recovery link rather than an account password', function () {
    $response = $this->withToken($this->actorToken)->postJson($this->endpoint)->assertOk()
        ->assertJsonMissingPath('password')->assertJsonMissingPath('token')
        ->assertJsonMissingPath('access_token');
    Notification::assertNotSentTo($this->target, PasswordResetByAdminNotification::class);
    $notification = Notification::sent($this->target, ResetPasswordNotification::class)->sole();
    expect(Password::tokenExists($this->target, $notification->token))->toBeTrue();
    $mail = $notification->toMail($this->target);
    parse_str(parse_url($mail->actionUrl, PHP_URL_QUERY), $query);
    expect($query['token'])->toBe($notification->token)
        ->and($query['email'])->toBe($this->target->email);
    $response->assertDontSee($notification->token);
    $audit = AuditLog::where('action', 'user.password_reset')->sole();
    expect($audit->user_id)->toBe($this->actor->id)
        ->and($audit->meta['user_id'])->toBe($this->target->id)
        ->and($audit->getRawOriginal('meta'))->not->toContain($notification->token)
        ->not->toContain($this->target->fresh()->password);

    Auth::forgetGuards();
    $payload = ['email' => $this->target->email, 'token' => $notification->token,
        'password' => 'new-password-123', 'password_confirmation' => 'new-password-123'];
    $this->postJson('/api/password/reset', $payload)->assertOk();
    expect(Hash::check('new-password-123', $this->target->fresh()->password))->toBeTrue();
    $this->postJson('/api/password/reset', $payload)->assertBadRequest();
});

it('T09 rolls back credential and reset-token changes on audit persistence failure', function () {
    $oldReset = Password::createToken($this->target);
    $before = $this->target->fresh()->getRawOriginal();
    $beforeLogs = AuditLog::count();
    $injected = 0;
    AuditLog::creating(function (AuditLog $log) use (&$injected) {
        if ($log->action === 'user.password_reset') {
            $injected++;
            throw new RuntimeException('Synthetic T09 audit failure');
        }
    });

    $this->withToken($this->actorToken)->postJson($this->endpoint)->assertServerError();
    expect($injected)->toBe(1)
        ->and($this->target->fresh()->getRawOriginal())->toBe($before)
        ->and($this->target->tokens()->count())->toBe(2)
        ->and(Password::tokenExists($this->target, $oldReset))->toBeTrue()
        ->and(AuditLog::count())->toBe($beforeLogs);
    Notification::assertNothingSent();
});

it('T09 denies non-superadmin reset requests without changing credentials', function () {
    $other = User::factory()->create(['role' => UserRole::ADMIN]);
    $before = $this->target->fresh()->getRawOriginal();
    $this->withToken($other->createToken('admin')->plainTextToken)
        ->postJson($this->endpoint)->assertForbidden();
    expect($this->target->fresh()->getRawOriginal())->toBe($before)
        ->and($this->target->tokens()->count())->toBe(2);
    Notification::assertNothingSent();
});
