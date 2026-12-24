<?php

use App\Enums\RoomStatus;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Models\Room;

it('excludes overlapping reservations and unavailable rooms from public availability', function () {
    $hotel = Hotel::factory()->create();
    $other = Hotel::factory()->create();
    $this->travelTo(now()->setDate(2026, 1, 10)->startOfDay());

    $blocked = Room::factory()->create(['hotel_id' => $hotel->id, 'type' => 'Standard', 'status' => RoomStatus::AVAILABLE, 'price' => 100]);
    Room::factory()->create(['hotel_id' => $hotel->id, 'type' => 'Standard', 'status' => RoomStatus::AVAILABLE, 'price' => 150]);
    Room::factory()->create(['hotel_id' => $hotel->id, 'type' => 'Standard', 'status' => RoomStatus::MAINTENANCE, 'price' => 50]);
    Room::factory()->create(['hotel_id' => $other->id, 'type' => 'Standard', 'status' => RoomStatus::AVAILABLE, 'price' => 20]);
    Reservation::factory()->create(['room_id' => $blocked->id, 'status' => 'confirmed', 'check_in' => '2026-01-12', 'check_out' => '2026-01-15']);

    $this->getJson("/api/customer/hotels/{$hotel->id}/availability?start=2026-01-13&end=2026-01-14")
        ->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.type', 'Standard')
        ->assertJsonPath('data.0.totalRooms', 3)
        ->assertJsonPath('data.0.availableRooms', 1)
        ->assertJsonPath('data.0.priceFrom', 150);
});

it('rejects missing or reversed availability dates', function (string $query) {
    $hotel = Hotel::factory()->create();
    $this->getJson("/api/customer/hotels/{$hotel->id}/availability{$query}")->assertBadRequest();
})->with(['missing' => [''], 'reversed' => ['?start=2026-01-15&end=2026-01-12']]);
