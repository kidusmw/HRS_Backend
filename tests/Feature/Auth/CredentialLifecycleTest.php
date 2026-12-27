<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Hotel;
use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\PersonalAccessToken;

beforeEach(function () {
    Notification::fake();
    $hotel = Hotel::factory()->create();
    $this->target = User::factory()->create([
        'role' => UserRole::MANAGER,
        'hotel_id' => $hotel->id,
        'password' => 'old-password-123',
        'email_verified_at' => now()->subDay(),
    ]);
    $this->admin = User::factory()->create(['role' => UserRole::ADMIN, 'hotel_id' => $hotel->id]);
    $this->super = User::factory()->create(['role' => UserRole::SUPERADMIN]);
    $this->targetToken = $this->target->createToken('target')->plainTextToken;
    $this->adminToken = $this->admin->createToken('admin')->plainTextToken;
    $this->superToken = $this->super->createToken('super')->plainTextToken;
});

function ir01CredentialEndpoint($test, string $path): array
{
    return match ($path) {
        'profile' => ['/api/profile', $test->targetToken],
        'admin' => ["/api/admin/users/{$test->target->id}", $test->adminToken],
        'superadmin' => ["/api/super_admin/users/{$test->target->id}", $test->superToken],
    };
}

it('IR01 F01 invalidates prior verification and credentials after email replacement and permits fresh verification', function (string $path) {
    [$uri, $actorToken] = ir01CredentialEndpoint($this, $path);
    $oldEmail = $this->target->email;
    $oldRecovery = Password::createToken($this->target);
    $oldLink = URL::temporarySignedRoute('verification.verify', now()->addMinutes(30), [
        'id' => $this->target->id, 'hash' => sha1($oldEmail),
    ]);
    $newEmail = 'replacement@example.test';

    $this->withToken($actorToken)->putJson($uri, ['email' => $newEmail])->assertOk();
    $changed = $this->target->fresh();
    expect($changed->email)->toBe($newEmail)
        ->and($changed->email_verified_at)->toBeNull()
        ->and($changed->tokens()->count())->toBe(0)
        ->and(PersonalAccessToken::findToken($this->adminToken))->not->toBeNull()
        ->and(PersonalAccessToken::findToken($this->superToken))->not->toBeNull();
    $this->assertDatabaseMissing('password_reset_tokens', ['email' => $oldEmail]);

    Auth::forgetGuards();
    $this->withToken($this->targetToken)->getJson('/api/profile')->assertUnauthorized();
    $this->postJson('/api/login', ['email' => $newEmail, 'password' => 'old-password-123'])->assertForbidden();
    $this->getJson($oldLink)->assertForbidden();

    $notification = Notification::sent($changed, VerifyEmail::class)->sole();
    $this->getJson($notification->toMail($changed)->actionUrl)->assertOk();
    expect($changed->fresh()->email_verified_at)->not->toBeNull();
    $response = $this->postJson('/api/login', ['email' => $newEmail, 'password' => 'old-password-123'])->assertOk();
    Auth::forgetGuards();
    $this->withToken($response->json('access_token'))->getJson('/api/profile')->assertOk()
        ->assertJsonPath('data.id', $changed->id);
    $this->postJson('/api/password/reset', [
        'email' => $newEmail, 'token' => $oldRecovery,
        'password' => 'must-not-work-123', 'password_confirmation' => 'must-not-work-123',
    ])->assertBadRequest();
})->with(['profile', 'admin', 'superadmin']);

it('IR01 F01 leaves verification and credentials intact for an unchanged email', function (string $path) {
    [$uri, $actorToken] = ir01CredentialEndpoint($this, $path);
    $oldTimestamp = $this->target->getRawOriginal('email_verified_at');
    $recovery = Password::createToken($this->target);
    $this->withToken($actorToken)->putJson($uri, ['email' => $this->target->email])->assertOk();
    expect($this->target->fresh()->getRawOriginal('email_verified_at'))->toBe($oldTimestamp)
        ->and(PersonalAccessToken::findToken($this->targetToken))->not->toBeNull()
        ->and(Password::tokenExists($this->target->fresh(), $recovery))->toBeTrue();
    Notification::assertNothingSent();
})->with(['profile', 'admin', 'superadmin']);

it('IR01 F02 revokes only target bearer and recovery credentials on administrative password replacement', function (string $path) {
    [$uri, $actorToken] = ir01CredentialEndpoint($this, $path);
    $oldRecovery = Password::createToken($this->target);
    $unrelatedRecovery = Password::createToken($this->admin);
    $this->withToken($actorToken)->putJson($uri, ['password' => 'replacement-password-123'])->assertOk();
    $updated = $this->target->fresh();
    expect(Hash::check('replacement-password-123', $updated->password))->toBeTrue()
        ->and($updated->email_verified_at)->not->toBeNull()
        ->and($updated->tokens()->count())->toBe(0)
        ->and(Password::tokenExists($updated, $oldRecovery))->toBeFalse()
        ->and(PersonalAccessToken::findToken($this->adminToken))->not->toBeNull()
        ->and(PersonalAccessToken::findToken($this->superToken))->not->toBeNull()
        ->and(Password::tokenExists($this->admin, $unrelatedRecovery))->toBeTrue();
    Auth::forgetGuards();
    $this->withToken($this->targetToken)->getJson('/api/profile')->assertUnauthorized();
    Auth::forgetGuards();
    $this->withToken($this->adminToken)->getJson('/api/profile')->assertOk()
        ->assertJsonPath('data.id', $this->admin->id);
})->with(['admin', 'superadmin']);

it('IR01 F02 rolls back target account and credentials if administrative persistence fails', function (string $path) {
    [$uri, $actorToken] = ir01CredentialEndpoint($this, $path);
    $recovery = Password::createToken($this->target);
    $before = $this->target->fresh()->getRawOriginal();
    $tokenBefore = $this->target->tokens()->get()->map->getRawOriginal()->all();
    $auditCount = AuditLog::count();
    $injected = 0;

    User::updated(function (User $user) use (&$injected) {
        if ($user->id === $this->target->id && $user->wasChanged('password')) {
            $injected++;
            throw new RuntimeException('Synthetic IR01 credential persistence failure');
        }
    });
    $this->withToken($actorToken)->putJson($uri, ['password' => 'must-rollback-123'])->assertServerError();
    expect($injected)->toBe(1)
        ->and($this->target->fresh()->getRawOriginal())->toBe($before)
        ->and($this->target->tokens()->get()->map->getRawOriginal()->all())->toBe($tokenBefore)
        ->and(Password::tokenExists($this->target->fresh(), $recovery))->toBeTrue()
        ->and(AuditLog::count())->toBe($auditCount);
    Notification::assertNothingSent();
})->with(['admin', 'superadmin']);

it('IR01 F04 does not let recovery issued to an old email owner reset a different account', function (string $operation) {
    $oldEmail = $this->target->email;
    $oldRecovery = Password::createToken($this->target);
    if ($operation === 'replace') {
        $this->withToken($this->targetToken)->putJson('/api/profile', ['email' => 'moved@example.test'])->assertOk();
    } else {
        [$uri, $token] = ir01CredentialEndpoint($this, $operation);
        $this->withToken($token)->deleteJson($uri)->assertOk();
    }

    $successor = User::factory()->create(['email' => $oldEmail, 'password' => 'successor-password-123']);
    $before = $successor->fresh()->getRawOriginal();
    $successorToken = $successor->createToken('successor')->plainTextToken;
    Auth::forgetGuards();
    $response = $this->postJson('/api/password/reset', [
        'email' => $oldEmail, 'token' => $oldRecovery,
        'password' => 'must-not-work-123', 'password_confirmation' => 'must-not-work-123',
    ]);
    expect($successor->fresh()->getRawOriginal())->toBe($before)
        ->and(PersonalAccessToken::findToken($successorToken))->not->toBeNull();
    $response->assertBadRequest();
})->with(['replace', 'admin', 'superadmin']);
