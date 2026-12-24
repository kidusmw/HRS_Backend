<?php

use App\Enums\RoomStatus;
use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;

beforeEach(function () {
    $this->hotel = Hotel::factory()->create();
    $this->manager = User::factory()->create(['hotel_id' => $this->hotel->id, 'role' => UserRole::MANAGER]);
    $this->actingAs($this->manager, 'sanctum');
});

it('lists only receptionists of the manager hotel and reports supervision', function () {
    $local = User::factory()->create(['hotel_id' => $this->hotel->id, 'role' => UserRole::RECEPTIONIST, 'supervisor_id' => $this->manager->id, 'name' => 'Local Staff']);
    User::factory()->create(['hotel_id' => Hotel::factory()->create()->id, 'role' => UserRole::RECEPTIONIST, 'name' => 'Foreign Staff']);
    $this->getJson('/api/manager/employees')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $local->id)->assertJsonPath('data.0.underSupervision', true);
    $this->getJson('/api/manager/employees?search=Foreign')->assertOk()->assertJsonCount(0, 'data');
});

it('keeps booking filters and summary counts within the manager hotel', function () {
    $room = Room::factory()->create(['hotel_id' => $this->hotel->id]);
    $local = Reservation::factory()->create(['room_id' => $room->id, 'status' => 'confirmed']);
    Reservation::factory()->create(['room_id' => $room->id, 'status' => 'cancelled']);
    Reservation::factory()->create(['status' => 'confirmed']);
    $this->getJson('/api/manager/bookings?status=confirmed')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $local->id)->assertJsonPath('status_counts.confirmed', 1)
        ->assertJsonPath('status_counts.cancelled', 1)->assertJsonPath('total_active', 1);
});

it('reports current occupancy using only hotel rooms', function () {
    Room::factory()->create(['hotel_id' => $this->hotel->id, 'status' => RoomStatus::OCCUPIED]);
    Room::factory()->create(['hotel_id' => $this->hotel->id, 'status' => RoomStatus::AVAILABLE]);
    Room::factory()->create(['status' => RoomStatus::OCCUPIED]);
    $data = $this->getJson('/api/manager/occupancy')->assertOk()->assertJsonPath('data.0.label', 'Today')
        ->assertJsonPath('data.0.roomsOccupied', 1)->assertJsonPath('data.0.roomsAvailable', 1)->json('data.0');
    expect((float) $data['occupancyRate'])->toBe(50.0);
});
