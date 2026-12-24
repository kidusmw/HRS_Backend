<?php

use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;

beforeEach(function () {
    $this->hotel = Hotel::factory()->create();
    $this->admin = User::factory()->create(['role' => UserRole::ADMIN, 'hotel_id' => $this->hotel->id]);
    $this->manager = User::factory()->create(['role' => UserRole::MANAGER, 'hotel_id' => $this->hotel->id]);
    $this->payload = [
        'name' => 'Receptionist One',
        'email' => 'staff@example.com',
        'password' => 'password123',
        'role' => 'receptionist',
        'supervisor_id' => $this->manager->id,
    ];
});

it('creates hotel-scoped staff through the legacy route', function () {
    $this->actingAs($this->admin, 'sanctum')->postJson('/api/staff', $this->payload)->assertCreated();
    $staff = User::where('email', $this->payload['email'])->sole();
    expect($staff->role)->toBe(UserRole::RECEPTIONIST)
        ->and($staff->hotel_id)->toBe($this->hotel->id)
        ->and($staff->supervisor_id)->toBe($this->manager->id)
        ->and(Hash::check('password123', $staff->password))->toBeTrue();
});

it('rejects unauthorized staff creation without writing a user', function (UserRole $role) {
    $actor = User::factory()->create(['role' => $role, 'hotel_id' => $this->hotel->id]);
    $this->actingAs($actor, 'sanctum')->postJson('/api/staff', $this->payload)->assertForbidden();
    $this->assertDatabaseMissing('users', ['email' => $this->payload['email']]);
})->with([UserRole::CLIENT, UserRole::RECEPTIONIST, UserRole::MANAGER]);

it('rejects guest staff creation', function () {
    $this->postJson('/api/staff', $this->payload)->assertUnauthorized();
    $this->assertDatabaseMissing('users', ['email' => $this->payload['email']]);
});

it('rejects a receptionist without a supervisor', function () {
    $this->actingAs($this->admin, 'sanctum')->postJson('/api/staff',
        array_replace($this->payload, ['supervisor_id' => null]))->assertUnprocessable();
    $this->assertDatabaseMissing('users', ['email' => $this->payload['email']]);
});

it('rejects a supervisor from another hotel', function () {
    $other = User::factory()->create(['role' => UserRole::MANAGER, 'hotel_id' => Hotel::factory()->create()->id]);
    $this->actingAs($this->admin, 'sanctum')->postJson('/api/staff',
        array_replace($this->payload, ['supervisor_id' => $other->id]))
        ->assertUnprocessable()->assertJsonValidationErrors(['supervisor_id']);
    $this->assertDatabaseMissing('users', ['email' => $this->payload['email']]);
});

it('does not let an administrator read or mutate another hotel staff account', function () {
    $other = User::factory()->create(['role' => UserRole::MANAGER, 'hotel_id' => Hotel::factory()->create()->id]);
    $original = $other->name;
    $this->actingAs($this->admin, 'sanctum');
    $this->getJson("/api/admin/users/{$other->id}")->assertNotFound();
    $this->putJson("/api/admin/users/{$other->id}", ['name' => 'Changed'])->assertNotFound();
    $this->deleteJson("/api/admin/users/{$other->id}")->assertNotFound();
    expect($other->fresh()->name)->toBe($original);
});

it('allows newly created staff to log in', function () {
    $this->actingAs($this->admin, 'sanctum')->postJson('/api/staff', $this->payload)->assertCreated();
    $this->postJson('/api/login', ['email' => $this->payload['email'], 'password' => $this->payload['password']])
        ->assertOk()->assertJsonPath('message', 'Login successful');
});

it('revokes tokens on a role or active-state change', function (array $change) {
    $token = $this->manager->createToken('old')->plainTextToken;
    $this->manager->update($change);
    expect(PersonalAccessToken::findToken($token))->toBeNull();
    $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $this->manager->id]);
})->with([
    'role change' => [['role' => UserRole::RECEPTIONIST]],
    'deactivation' => [['active' => false]],
]);

it('issues the expected stored abilities to admins and customers', function (UserRole $role, array $abilities) {
    $user = User::factory()->create(['role' => $role, 'password' => 'password123']);
    $token = $this->postJson('/api/login', ['email' => $user->email, 'password' => 'password123'])
        ->assertOk()->json('access_token');
    expect(PersonalAccessToken::findToken($token)->abilities)->toEqualCanonicalizing($abilities);
})->with([
    'admin' => [UserRole::ADMIN, ['user.create', 'user.read', 'user.update', 'user.deactivate', 'staff.manage', 'reservation.manage', 'room.manage']],
    'customer' => [UserRole::CLIENT, ['reservation.create', 'reservation.read', 'profile.update']],
]);
