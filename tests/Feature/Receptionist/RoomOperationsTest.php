<?php

use App\Enums\RoomStatus;
use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;

beforeEach(function () {
    $this->hotel = Hotel::factory()->create();
    $this->room = Room::factory()->create(['hotel_id' => $this->hotel->id, 'type' => 'Standard', 'price' => 100, 'status' => RoomStatus::AVAILABLE]);
    $this->other = Room::factory()->create(['type' => 'Standard', 'status' => RoomStatus::AVAILABLE]);
    $this->actor = User::factory()->create(['hotel_id' => $this->hotel->id, 'role' => UserRole::RECEPTIONIST]);
    $this->actingAs($this->actor, 'sanctum');
});

it('lists only local rooms and excludes overlapping reservations from availability', function () {
    $this->getJson('/api/receptionist/rooms')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->room->id);
    $url = '/api/receptionist/rooms/available?check_in=2026-04-11&check_out=2026-04-13&room_type=Standard';
    $this->getJson($url)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->room->id);
    Reservation::factory()->create(['room_id' => $this->room->id, 'status' => 'confirmed', 'check_in' => '2026-04-10', 'check_out' => '2026-04-14']);
    $this->getJson($url)->assertOk()->assertJsonCount(0, 'data');
});

it('allows status changes without changing price and denies foreign room changes', function () {
    $this->patchJson("/api/receptionist/rooms/{$this->room->id}/status", ['status' => 'maintenance', 'price' => 1])
        ->assertOk()->assertJsonPath('data.status', 'maintenance');
    expect($this->room->fresh()->status)->toBe(RoomStatus::MAINTENANCE)
        ->and((float) $this->room->fresh()->price)->toBe(100.0);
    $this->assertDatabaseHas('audit_logs', ['action' => 'room.status.updated', 'user_id' => $this->actor->id]);
    $this->patchJson("/api/receptionist/rooms/{$this->other->id}/status", ['status' => 'maintenance'])->assertNotFound();
    expect($this->other->fresh()->status)->toBe(RoomStatus::AVAILABLE);
});

it('rejects invalid status and occupied status without a reservation', function (string $status) {
    $this->patchJson("/api/receptionist/rooms/{$this->room->id}/status", ['status' => $status])->assertUnprocessable();
    expect($this->room->fresh()->status)->toBe(RoomStatus::AVAILABLE);
})->with(['invalid', 'occupied']);

it('keeps reservation listing and status filtering inside the receptionist hotel', function () {
    $own = Reservation::factory()->create(['room_id' => $this->room->id, 'status' => 'confirmed']);
    Reservation::factory()->create(['room_id' => $this->room->id, 'status' => 'cancelled']);
    Reservation::factory()->create(['room_id' => $this->other->id, 'status' => 'confirmed']);
    $this->getJson('/api/receptionist/reservations?status=confirmed')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $own->id);
});
