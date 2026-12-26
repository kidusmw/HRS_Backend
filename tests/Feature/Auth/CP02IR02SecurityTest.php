<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Hotel;
use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\PersonalAccessToken;

it('SE-01 rolls back privileged account creation when required audit persistence fails', function (string $role) {
    $actor = User::factory()->create(['role' => UserRole::SUPERADMIN]);
    $hotel = Hotel::factory()->create(['primary_admin_id' => null]);
    $before = $hotel->fresh()->getRawOriginal();
    $users = User::count();
    $audits = AuditLog::count();
    $attempted = 0;

    AuditLog::creating(function (AuditLog $audit) use (&$attempted) {
        if ($audit->action === 'user.created') {
            $attempted++;
            throw new RuntimeException('Synthetic privileged creation audit failure');
        }
    });

    $this->actingAs($actor, 'sanctum')->postJson('/api/super_admin/users', [
        'name' => 'Atomic Creation',
        'email' => 'ir02-create@example.test',
        'password' => 'synthetic-password-123',
        'role' => $role,
        'hotel_id' => $role === 'admin' ? $hotel->id : null,
        'phone_number' => '+251911008201',
        'active' => true,
    ])->assertServerError();

    expect($attempted)->toBe(1)
        ->and(User::count())->toBe($users)
        ->and(User::where('email', 'ir02-create@example.test')->exists())->toBeFalse()
        ->and($hotel->fresh()->getRawOriginal())->toBe($before)
        ->and(AuditLog::count())->toBe($audits);
})->with(['admin', 'superadmin']);

it('SE-01 rolls back privileged account creation when hotel assignment fails', function () {
    $actor = User::factory()->create(['role' => UserRole::SUPERADMIN]);
    $hotel = Hotel::factory()->create(['primary_admin_id' => null]);
    $before = $hotel->fresh()->getRawOriginal();
    $users = User::count();
    $audits = AuditLog::count();
    $attempted = 0;

    Hotel::updating(function (Hotel $candidate) use ($hotel, &$attempted) {
        if ($candidate->id === $hotel->id && $candidate->isDirty('primary_admin_id')) {
            $attempted++;
            throw new RuntimeException('Synthetic primary admin assignment failure');
        }
    });

    $this->actingAs($actor, 'sanctum')->postJson('/api/super_admin/users', [
        'name' => 'Atomic Assignment',
        'email' => 'ir02-assign@example.test',
        'password' => 'synthetic-password-123',
        'role' => 'admin',
        'hotel_id' => $hotel->id,
        'phone_number' => '+251911008202',
        'active' => true,
    ])->assertServerError();

    expect($attempted)->toBe(1)
        ->and(User::count())->toBe($users)
        ->and($hotel->fresh()->getRawOriginal())->toBe($before)
        ->and(AuditLog::count())->toBe($audits);
});

it('SE-01 commits the privileged account assignment and audit together on success', function () {
    $actor = User::factory()->create(['role' => UserRole::SUPERADMIN]);
    $hotel = Hotel::factory()->create(['primary_admin_id' => null]);

    $response = $this->actingAs($actor, 'sanctum')->postJson('/api/super_admin/users', [
        'name' => 'Atomic Success',
        'email' => 'ir02-success@example.test',
        'password' => 'synthetic-password-123',
        'role' => 'admin',
        'hotel_id' => $hotel->id,
        'phone_number' => '+251911008203',
        'active' => true,
    ])->assertCreated()->assertJsonMissingPath('data.password');

    $created = User::where('email', 'ir02-success@example.test')->sole();
    $audit = AuditLog::where('action', 'user.created')->sole();
    expect($response->json('data.id'))->toBe($created->id)
        ->and($created->role)->toBe(UserRole::ADMIN)
        ->and($created->hotel_id)->toBe($hotel->id)
        ->and($created->hasVerifiedEmail())->toBeTrue()
        ->and(Hash::check('synthetic-password-123', $created->password))->toBeTrue()
        ->and($hotel->fresh()->primary_admin_id)->toBe($created->id)
        ->and($audit->user_id)->toBe($actor->id)
        ->and($audit->hotel_id)->toBe($hotel->id)
        ->and($audit->meta['user_id'])->toBe($created->id)
        ->and($audit->meta)->not->toHaveKey('password');
});

it('SE-02 recovers a committed unverified account after verification delivery fails', function (string $path) {
    $email = 'ir02-verification@example.test';
    $password = 'synthetic-password-123';
    $attempted = 0;
    Event::listen(NotificationSending::class, function (NotificationSending $event) use (&$attempted) {
        if ($event->notification instanceof VerifyEmail) {
            $attempted++;
            throw new RuntimeException('Synthetic verification transport failure');
        }
    });

    $oldLink = null;
    $oldToken = null;
    $oldEmail = null;
    if ($path === 'registration') {
        $response = $this->postJson('/api/register', [
            'name' => 'Verification Recovery',
            'email' => $email,
            'password' => $password,
            'password_confirmation' => $password,
            'phoneNumber' => '+251911008204',
        ]);
        $target = User::where('email', $email)->sole();
    } else {
        $hotel = Hotel::factory()->create();
        $target = User::factory()->create(['role' => UserRole::MANAGER, 'hotel_id' => $hotel->id, 'password' => $password]);
        $oldEmail = $target->email;
        $oldToken = $target->createToken('old')->plainTextToken;
        Password::createToken($target);
        $oldLink = URL::temporarySignedRoute('verification.verify', now()->addMinutes(30), [
            'id' => $target->id, 'hash' => sha1($oldEmail),
        ]);
        $actor = match ($path) {
            'profile' => $target,
            'admin' => User::factory()->create(['role' => UserRole::ADMIN, 'hotel_id' => $hotel->id]),
            'superadmin' => User::factory()->create(['role' => UserRole::SUPERADMIN]),
        };
        $token = $path === 'profile' ? $oldToken : $actor->createToken('actor')->plainTextToken;
        $uri = match ($path) {
            'profile' => '/api/profile',
            'admin' => "/api/admin/users/{$target->id}",
            'superadmin' => "/api/super_admin/users/{$target->id}",
        };
        $response = $this->withToken($token)->putJson($uri, ['email' => $email]);
        $target = $target->fresh();
    }

    // The recovery invariant applies after a committed identity change,
    // irrespective of the precise transport-failure HTTP error contract.
    $response->assertServerError()->assertJsonMissingPath('access_token');
    expect($attempted)->toBe(1)
        ->and($target->email)->toBe($email)
        ->and($target->email_verified_at)->toBeNull()
        ->and($target->tokens()->count())->toBe(0);
    if ($oldToken !== null) {
        expect(PersonalAccessToken::findToken($oldToken))->toBeNull();
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $oldEmail]);
    }

    Auth::forgetGuards();
    $this->flushHeaders();
    Notification::fake();
    $this->postJson('/api/login', ['email' => $email, 'password' => $password])->assertForbidden();
    Notification::assertNothingSent();

    $this->postJson('/api/email/verification-notification', [
        'email' => $email, 'password' => $password,
    ])->assertOk()->assertJsonMissingPath('access_token');
    $target = $target->fresh();
    expect($target->email_verified_at)->toBeNull()
        ->and($target->tokens()->count())->toBe(0);
    $notification = Notification::sent($target, VerifyEmail::class)->sole();
    if ($oldLink !== null) {
        $this->getJson($oldLink)->assertForbidden();
    }
    $this->getJson($notification->toMail($target)->actionUrl)->assertOk();
    expect($target->fresh()->hasVerifiedEmail())->toBeTrue();
    $this->postJson('/api/login', ['email' => $email, 'password' => $password])
        ->assertOk()->assertJsonStructure(['access_token']);
})->with(['registration', 'profile', 'admin', 'superadmin']);
