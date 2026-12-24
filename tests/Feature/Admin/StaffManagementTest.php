<?php

use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

beforeEach(function () {
    $this->hotel = Hotel::factory()->create();
    $this->admin = User::factory()->create(['hotel_id' => $this->hotel->id, 'role' => UserRole::ADMIN]);
    $this->manager = User::factory()->create(['hotel_id' => $this->hotel->id, 'role' => UserRole::MANAGER]);
    $this->actingAs($this->admin, 'sanctum');
});

it('lists local staff only and supports role filters', function () {
    $staff = User::factory()->create(['hotel_id' => $this->hotel->id, 'role' => UserRole::RECEPTIONIST, 'supervisor_id' => $this->manager->id]);
    User::factory()->create(['hotel_id' => Hotel::factory()->create()->id, 'role' => UserRole::MANAGER]);
    $this->getJson('/api/admin/users')->assertOk()->assertJsonCount(2, 'data');
    $this->getJson('/api/admin/users?role=receptionist')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $staff->id);
    $this->getJson("/api/admin/users/{$staff->id}")->assertOk()->assertJsonPath('data.id', $staff->id);
});

it('creates staff in the administrators own hotel with hashed credentials', function () {
    $foreign = Hotel::factory()->create();
    $this->postJson('/api/admin/users', ['name' => 'Synthetic Staff', 'email' => 'new-staff@example.test',
        'password' => 'synthetic-password', 'role' => 'receptionist', 'supervisor_id' => $this->manager->id,
        'hotel_id' => $foreign->id, 'phoneNumber' => '+251711000091'])->assertCreated();
    $staff = User::where('email', 'new-staff@example.test')->sole();
    expect($staff->hotel_id)->toBe($this->hotel->id)->and($staff->role)->toBe(UserRole::RECEPTIONIST)
        ->and($staff->supervisor_id)->toBe($this->manager->id)
        ->and(Hash::check('synthetic-password', $staff->password))->toBeTrue();
});

it('rejects creation of a privileged account through staff management', function () {
    $this->postJson('/api/admin/users', ['name' => 'Invalid Staff', 'email' => 'invalid-staff@example.test',
        'role' => 'superadmin', 'password' => 'synthetic-password'])->assertUnprocessable()->assertJsonValidationErrors('role');
    $this->assertDatabaseMissing('users', ['email' => 'invalid-staff@example.test']);
});
