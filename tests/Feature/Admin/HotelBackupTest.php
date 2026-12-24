<?php

use App\Enums\UserRole;
use App\Models\Backup;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    $this->hotel = Hotel::factory()->create();
    $this->actor = User::factory()->create(['hotel_id' => $this->hotel->id, 'role' => UserRole::ADMIN]);
    $this->actingAs($this->actor, 'sanctum');
});

it('creates a scoped hotel export and permits its download', function () {
    $room = Room::factory()->create(['hotel_id' => $this->hotel->id]);
    $reservation = Reservation::factory()->create(['room_id' => $room->id]);
    $foreignRoom = Room::factory()->create();
    Reservation::factory()->create(['room_id' => $foreignRoom->id]);
    $this->postJson('/api/admin/backups')->assertSuccessful();
    $backup = Backup::sole();
    expect($backup->status)->toBe('success')->and($backup->hotel_id)->toBe($this->hotel->id)
        ->and($backup->created_by)->toBe($this->actor->id);
    Storage::disk('local')->assertExists($backup->path);
    $bytes = Storage::disk('local')->get($backup->path);
    $data = json_decode($bytes, true, 512, JSON_THROW_ON_ERROR);
    expect($data['hotel']['id'])->toBe($this->hotel->id)
        ->and(array_column($data['rooms'], 'id'))->toBe([$room->id])
        ->and(array_column($data['reservations'], 'id'))->toBe([$reservation->id])
        ->and(array_column($data['users'], 'id'))->toBe([$this->actor->id])
        ->and((int) $backup->size_bytes)->toBe(strlen($bytes));
    expect($data['users'][0])->not->toHaveKey('password');
    $this->getJson("/api/admin/backups/{$backup->id}/download")->assertOk()->assertDownload(basename($backup->path));
    $this->assertDatabaseHas('audit_logs', ['action' => 'backup.completed', 'hotel_id' => $this->hotel->id]);
});

it('does not disclose foreign hotel or full backups in list or download', function () {
    $foreign = Hotel::factory()->create();
    $local = Backup::create(['type' => 'hotel', 'hotel_id' => $this->hotel->id, 'status' => 'success', 'path' => 'local.json', 'created_by' => $this->actor->id]);
    $other = Backup::create(['type' => 'hotel', 'hotel_id' => $foreign->id, 'status' => 'success', 'path' => 'other.json', 'created_by' => $this->actor->id]);
    $full = Backup::create(['type' => 'full', 'status' => 'success', 'path' => 'full.zip', 'created_by' => $this->actor->id]);
    foreach ([$local, $other, $full] as $backup) {
        Storage::disk('local')->put($backup->path, 'synthetic backup');
    }
    $this->getJson('/api/admin/backups')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $local->id);
    $this->getJson("/api/admin/backups/{$other->id}/download")->assertNotFound();
    $this->getJson("/api/admin/backups/{$full->id}/download")->assertNotFound();
});

it('rejects downloads for unavailable artifacts', function (string $status, bool $exists) {
    $backup = Backup::create(['type' => 'hotel', 'hotel_id' => $this->hotel->id, 'status' => $status, 'path' => 'missing.json', 'created_by' => $this->actor->id]);
    if ($exists) {
        Storage::disk('local')->put($backup->path, 'synthetic backup');
    }
    $this->getJson("/api/admin/backups/{$backup->id}/download")->assertNotFound();
})->with([['failed', true], ['running', true], ['success', false]]);
