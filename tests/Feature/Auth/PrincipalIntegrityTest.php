<?php

use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\User;
use Laravel\Sanctum\PersonalAccessToken;

beforeEach(function () {
    $this->hotel = Hotel::factory()->create();
    $this->admin = User::factory()->create(['role' => UserRole::ADMIN, 'hotel_id' => $this->hotel->id]);
    $this->manager = User::factory()->create(['role' => UserRole::MANAGER, 'hotel_id' => $this->hotel->id]);
    $this->payload = [
        'name' => 'Principal Test Staff',
        'email' => 'principal-staff@example.test',
        'password' => 'password123',
        'role' => 'receptionist',
        'supervisor_id' => $this->manager->id,
    ];
});

it('T01 authorizes a real bearer and writes only to its authenticated hotel', function () {
    $token = $this->admin->createToken('staff')->plainTextToken;
    $this->withToken($token)->postJson('/api/staff', $this->payload)->assertCreated();
    $staff = User::where('email', $this->payload['email'])->sole();
    expect($staff->hotel_id)->toBe($this->hotel->id)
        ->and($staff->supervisor_id)->toBe($this->manager->id)
        ->and($staff->role)->toBe(UserRole::RECEPTIONIST);
});

it('T01 rejects a web principal mixed with an administrator bearer without any staff write', function (UserRole $role) {
    $other = User::factory()->create(['role' => $role, 'hotel_id' => Hotel::factory()->create()->id]);
    $token = $this->admin->createToken('staff')->plainTextToken;
    $before = User::count();
    $this->actingAs($other, 'web')->withToken($token)
        ->postJson('/api/staff', $this->payload)->assertUnauthorized();
    expect(User::count())->toBe($before);
    $this->assertDatabaseMissing('users', ['email' => $this->payload['email']]);
})->with([UserRole::CLIENT, UserRole::ADMIN]);

it('T01 rejects a session even when its supplied bearer belongs to the same user', function () {
    $token = $this->admin->createToken('staff')->plainTextToken;
    $this->actingAs($this->admin, 'web')->withToken($token)
        ->postJson('/api/staff', $this->payload)->assertUnauthorized();
    $this->assertDatabaseMissing('users', ['email' => $this->payload['email']]);
});

it('T01 rejects expired and revoked administrator bearers with or without a session', function (string $condition, bool $session) {
    config(['sanctum.expiration' => 60]);
    $token = $this->admin->createToken('staff')->plainTextToken;
    $stored = PersonalAccessToken::findToken($token);
    match ($condition) {
        'global expiry' => $stored->forceFill(['created_at' => now()->subHours(2)])->save(),
        'individual expiry' => $stored->forceFill(['expires_at' => now()->subMinute()])->save(),
        'revoked' => $stored->delete(),
    };
    if ($session) {
        $this->actingAs($this->admin, 'web');
    }
    $this->withToken($token)->postJson('/api/staff', $this->payload)->assertUnauthorized();
    $this->assertDatabaseMissing('users', ['email' => $this->payload['email']]);
})->with(['global expiry', 'individual expiry', 'revoked'])->with([false, true]);

it('T01 rejects a malformed bearer alongside a session', function () {
    $this->actingAs($this->admin, 'web')->withToken('invalid-token')
        ->postJson('/api/staff', $this->payload)->assertUnauthorized();
    $this->assertDatabaseMissing('users', ['email' => $this->payload['email']]);
});

it('T01 preserves account state denials for real bearer authentication', function (array $state) {
    $this->admin->forceFill($state)->save();
    $token = $this->admin->createToken('staff')->plainTextToken;
    $this->withToken($token)->postJson('/api/staff', $this->payload)->assertForbidden();
    $this->assertDatabaseMissing('users', ['email' => $this->payload['email']]);
})->with([[['active' => false]], [['email_verified_at' => null]]]);

it('T01 keeps a valid session without a bearer usable on role protected routes', function () {
    $this->actingAs($this->admin, 'web')->postJson('/api/staff', $this->payload)->assertCreated();
    expect(User::where('email', $this->payload['email'])->sole()->hotel_id)->toBe($this->hotel->id);
});
