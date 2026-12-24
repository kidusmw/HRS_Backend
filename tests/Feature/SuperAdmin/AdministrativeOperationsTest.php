<?php

use App\Enums\UserRole;
use App\Models\Backup;
use App\Models\Hotel;
use App\Models\NotificationRead;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    $this->actor = User::factory()->create(['role' => UserRole::SUPERADMIN]);
    $this->actingAs($this->actor, 'sanctum');
});

it('retrieves user and hotel details without disclosing user credentials', function () {
    $hotel = Hotel::factory()->create();
    $user = User::factory()->create();
    $this->getJson("/api/super_admin/users/{$user->id}")->assertOk()->assertJsonPath('data.id', $user->id)
        ->assertJsonMissingPath('data.password')->assertJsonMissingPath('data.remember_token');
    $this->getJson("/api/super_admin/hotels/{$hotel->id}")->assertOk()->assertJsonPath('data.id', $hotel->id);
    $this->getJson('/api/super_admin/users/'.($user->id + 100000))->assertNotFound();
    $this->getJson('/api/super_admin/hotels/'.($hotel->id + 100000))->assertNotFound();
});

it('deletes an unused account but prevents self deletion', function () {
    $user = User::factory()->create();
    $this->deleteJson("/api/super_admin/users/{$this->actor->id}")->assertUnprocessable();
    expect($this->actor->fresh())->not->toBeNull();
    $this->deleteJson("/api/super_admin/users/{$user->id}")->assertOk();
    $this->assertDatabaseMissing('users', ['id' => $user->id]);
    $this->assertDatabaseHas('audit_logs', ['action' => 'user.deleted', 'user_id' => $this->actor->id]);
});

it('filters global audit records and retrieves individual hotel logs', function () {
    $hotel = Hotel::factory()->create();
    $global = AuditLogger::log('synthetic.global', $this->actor, null);
    $local = AuditLogger::log('synthetic.local', $this->actor, $hotel->id);
    $this->getJson('/api/super_admin/logs?hotelId=0')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $global->id);
    $this->getJson("/api/super_admin/logs/{$local->id}")->assertOk()->assertJsonPath('data.id', $local->id);
    $this->getJson('/api/super_admin/logs/'.($local->id + 100000))->assertNotFound();
});

it('creates and downloads a selected hotel export', function () {
    $hotel = Hotel::factory()->create();
    $room = Room::factory()->create(['hotel_id' => $hotel->id]);
    $reservation = Reservation::factory()->create(['room_id' => $room->id]);
    Reservation::factory()->create();
    $this->postJson("/api/super_admin/backups/hotel/{$hotel->id}")->assertSuccessful();
    $backup = Backup::sole();
    expect($backup->hotel_id)->toBe($hotel->id)->and($backup->status)->toBe('success');
    Storage::disk('local')->assertExists($backup->path);
    $data = json_decode(Storage::disk('local')->get($backup->path), true, 512, JSON_THROW_ON_ERROR);
    expect(array_column($data['reservations'], 'id'))->toBe([$reservation->id]);
    $this->getJson("/api/super_admin/backups/{$backup->id}/download")->assertOk()->assertDownload(basename($backup->path));
});

it('rejects a missing or failed backup download', function (string $status) {
    $hotel = Hotel::factory()->create();
    $backup = Backup::create(['type' => 'hotel', 'hotel_id' => $hotel->id, 'status' => $status, 'path' => 'missing.json', 'created_by' => $this->actor->id]);
    if ($status === 'failed') {
        Storage::disk('local')->put($backup->path, 'synthetic');
    }
    $this->getJson("/api/super_admin/backups/{$backup->id}/download")->assertNotFound();
})->with(['failed', 'success']);

it('shows system notifications across hotels with per-user idempotent read state', function () {
    $hotel = Hotel::factory()->create();
    $peer = User::factory()->create(['role' => UserRole::SUPERADMIN]);
    $log = AuditLogger::log('user.created', $this->actor, $hotel->id, ['user_name' => 'Synthetic User']);
    $this->getJson('/api/super_admin/notifications')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $log->id)->assertJsonPath('data.0.status', 'unread');
    $this->patchJson("/api/super_admin/notifications/{$log->id}/read")->assertOk();
    $this->patchJson("/api/super_admin/notifications/{$log->id}/read")->assertOk();
    expect(NotificationRead::count())->toBe(1);
    $this->getJson('/api/super_admin/notifications')->assertOk()->assertJsonPath('data.0.status', 'read');
    $this->actingAs($peer, 'sanctum')->getJson('/api/super_admin/notifications')->assertOk()->assertJsonPath('data.0.status', 'unread');
});

it('denies hotel administrators access to global administrative operations', function () {
    $hotel = Hotel::factory()->create();
    $admin = User::factory()->create(['role' => UserRole::ADMIN, 'hotel_id' => $hotel->id]);
    $this->actingAs($admin, 'sanctum');
    $this->getJson("/api/super_admin/users/{$this->actor->id}")->assertForbidden();
    $this->deleteJson("/api/super_admin/users/{$this->actor->id}")->assertForbidden();
    $this->getJson("/api/super_admin/hotels/{$hotel->id}")->assertForbidden();
    $this->getJson('/api/super_admin/logs')->assertForbidden();
    $this->getJson('/api/super_admin/logs/1')->assertForbidden();
    $this->postJson("/api/super_admin/backups/hotel/{$hotel->id}")->assertForbidden();
    $this->getJson('/api/super_admin/backups/1/download')->assertForbidden();
    $this->getJson('/api/super_admin/notifications')->assertForbidden();
    $this->patchJson('/api/super_admin/notifications/1/read')->assertForbidden();
    expect($this->actor->fresh())->not->toBeNull();
});
