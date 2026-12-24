<?php

use App\Enums\RoomStatus;
use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 2, 15)->startOfDay());
    $this->hotel = Hotel::factory()->create();
    $this->room = Room::factory()->create(['hotel_id' => $this->hotel->id, 'status' => RoomStatus::OCCUPIED, 'type' => 'Standard', 'price' => 100]);
    Room::factory()->create(['hotel_id' => $this->hotel->id, 'status' => RoomStatus::AVAILABLE]);
    $this->foreign = Room::factory()->create(['status' => RoomStatus::OCCUPIED, 'price' => 900]);
});

it('reports hotel-local revenue, booking count and current room availability', function () {
    Reservation::factory()->create(['room_id' => $this->room->id, 'status' => 'checked_in', 'check_in' => '2026-02-15', 'check_out' => '2026-02-16', 'total_amount' => 100]);
    Reservation::factory()->create(['room_id' => $this->foreign->id, 'status' => 'checked_in', 'check_in' => '2026-02-15', 'check_out' => '2026-02-16', 'total_amount' => 900]);
    $actor = User::factory()->create(['hotel_id' => $this->hotel->id, 'role' => UserRole::MANAGER]);
    $data = $this->actingAs($actor, 'sanctum')->getJson('/api/manager/reports?range=today')->assertOk()
        ->assertJsonPath('data.bookings.total', 1)
        ->assertJsonPath('data.occupancy.roomsOccupied', 1)
        ->assertJsonPath('data.occupancy.roomsAvailable', 1)->json('data');
    expect((float) $data['revenue']['total'])->toBe(100.0)
        ->and((float) $data['occupancy']['rate'])->toBe(50.0)
        ->and((float) $data['metrics']['adr'])->toBe(100.0)
        ->and((float) $data['metrics']['revpar'])->toBe(50.0);
});

it('excludes cancelled bookings from revenue but counts cancellations', function () {
    Reservation::factory()->create(['room_id' => $this->room->id, 'status' => 'cancelled', 'check_in' => '2026-02-15', 'check_out' => '2026-02-16']);
    $actor = User::factory()->create(['hotel_id' => $this->hotel->id, 'role' => UserRole::MANAGER]);
    $data = $this->actingAs($actor, 'sanctum')->getJson('/api/manager/reports?range=today')->assertOk()
        ->assertJsonPath('data.bookings.cancellations', 1)->json('data');
    expect((float) $data['revenue']['total'])->toBe(0.0)
        ->and((float) $data['metrics']['adr'])->toBe(0.0);
});

it('reports only local arrivals departures and in-house guests', function () {
    $arrival = Reservation::factory()->create(['room_id' => $this->room->id, 'status' => 'checked_in', 'check_in' => '2026-02-15', 'check_out' => '2026-02-16']);
    $departure = Reservation::factory()->create(['room_id' => $this->room->id, 'status' => 'checked_out', 'check_in' => '2026-02-14', 'check_out' => '2026-02-15']);
    Reservation::factory()->create(['room_id' => $this->foreign->id, 'status' => 'checked_in', 'check_in' => '2026-02-15', 'check_out' => '2026-02-16']);
    Reservation::factory()->create(['room_id' => $this->room->id, 'status' => 'cancelled', 'check_in' => '2026-02-15', 'check_out' => '2026-02-16']);
    $actor = User::factory()->create(['hotel_id' => $this->hotel->id, 'role' => UserRole::RECEPTIONIST]);
    $this->actingAs($actor, 'sanctum')->getJson('/api/receptionist/reports?range=today')->assertOk()
        ->assertJsonPath('arrivals.total', 1)->assertJsonPath('arrivals.list.0.id', $arrival->id)
        ->assertJsonPath('departures.total', 1)->assertJsonPath('departures.list.0.id', $departure->id)
        ->assertJsonPath('inHouse.total', 1)->assertJsonPath('inHouse.list.0.id', $arrival->id)
        ->assertJsonPath('occupancy.totalRooms', 2)->assertJsonPath('occupancy.occupiedRooms', 1)
        ->assertJsonPath('dateRange.start', '2026-02-15')->assertJsonPath('dateRange.end', '2026-02-15');
});
