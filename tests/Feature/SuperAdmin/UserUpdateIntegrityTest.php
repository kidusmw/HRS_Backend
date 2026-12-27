<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Hotel;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\Hash;

beforeEach(function () {
    $this->actor = User::factory()->create(['role' => UserRole::SUPERADMIN]);
    $this->actingAs($this->actor, 'sanctum');
    $this->oldHotel = Hotel::factory()->create();
    $this->newHotel = Hotel::factory()->create();
    $this->target = User::factory()->create([
        'role' => UserRole::ADMIN,
        'hotel_id' => $this->oldHotel->id,
    ]);
    $this->oldHotel->forceFill(['primary_admin_id' => $this->target->id])->save();
});

it('T08 updates credentials and hotel assignment without recording secrets in audit metadata', function () {
    $password = 'Synthetic-T08-password-123!';
    $oldHash = $this->target->fresh()->password;

    $this->putJson("/api/super_admin/users/{$this->target->id}", [
        'name' => 'Updated Administrator',
        'password' => $password,
        'hotel_id' => $this->newHotel->id,
    ])->assertOk()->assertJsonMissingPath('data.password');

    $updated = $this->target->fresh();
    expect(Hash::check($password, $updated->password))->toBeTrue()
        ->and($updated->password)->not->toBe($oldHash)
        ->and($updated->hotel_id)->toBe($this->newHotel->id)
        ->and($this->oldHotel->fresh()->primary_admin_id)->toBeNull()
        ->and($this->newHotel->fresh()->primary_admin_id)->toBe($updated->id);

    $log = AuditLog::where('action', 'user.updated')->sole();
    expect($log->user_id)->toBe($this->actor->id)
        ->and($log->hotel_id)->toBe($this->newHotel->id)
        ->and($log->meta['user_id'])->toBe($updated->id)
        ->and($log->meta['changes'])->toMatchArray([
            'name' => 'Updated Administrator',
            'hotel_id' => $this->newHotel->id,
        ]);
    expect($log->meta['changes'])->not->toHaveKey('password');
    $serialized = $log->getRawOriginal('meta');
    expect($serialized)->not->toContain($password)
        ->not->toContain($oldHash)
        ->not->toContain($updated->password);
});

it('T08 audit helper rejects credential fields even when supplied directly', function () {
    $password = 'Synthetic-T08-direct-secret!';
    $hash = Hash::make($password);
    AuditLogger::logUserUpdated($this->target, [
        'name' => 'Safe change',
        'password' => $password,
        'password_hash' => $hash,
        'remember_token' => 'synthetic-token',
    ], $this->actor);

    $log = AuditLog::where('action', 'user.updated')->sole();
    expect($log->meta['changes'])->toBe(['name' => 'Safe change']);
    expect($log->getRawOriginal('meta'))->not->toContain($password)
        ->not->toContain($hash)
        ->not->toContain('synthetic-token');
});

it('T08 rolls back user, assignments and audit when a subsequent write fails', function (string $failure) {
    $before = [
        $this->target->fresh()->getRawOriginal(),
        $this->oldHotel->fresh()->getRawOriginal(),
        $this->newHotel->fresh()->getRawOriginal(),
    ];
    $beforeLogs = AuditLog::count();
    $injected = 0;
    if ($failure === 'hotel') {
        Hotel::updating(function (Hotel $hotel) use (&$injected) {
            if ($hotel->id === $this->newHotel->id && $hotel->primary_admin_id === $this->target->id) {
                $injected++;
                throw new RuntimeException('Synthetic hotel persistence failure');
            }
        });
    } else {
        AuditLog::creating(function (AuditLog $log) use (&$injected) {
            if ($log->action === 'user.updated') {
                $injected++;
                throw new RuntimeException('Synthetic audit persistence failure');
            }
        });
    }

    $this->putJson("/api/super_admin/users/{$this->target->id}", [
        'name' => 'Must roll back',
        'password' => 'Synthetic-T08-rollback!',
        'hotel_id' => $this->newHotel->id,
    ])->assertServerError();

    expect($injected)->toBe(1);
    expect([
        $this->target->fresh()->getRawOriginal(),
        $this->oldHotel->fresh()->getRawOriginal(),
        $this->newHotel->fresh()->getRawOriginal(),
    ])->toBe($before);
    expect(AuditLog::count())->toBe($beforeLogs);
})->with(['hotel', 'audit']);
