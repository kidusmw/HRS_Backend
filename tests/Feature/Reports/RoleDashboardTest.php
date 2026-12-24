<?php

use App\Enums\RoomStatus;
use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;

it('keeps dashboard occupancy and reservation counts local to each role hotel', function (string $role, string $path) {
    $this->travelTo(now()->setDate(2026, 3, 15)->startOfDay());
    $hotel = Hotel::factory()->create();
    $occupied = Room::factory()->create(['hotel_id' => $hotel->id, 'status' => RoomStatus::OCCUPIED, 'price' => 100]);
    Room::factory()->create(['hotel_id' => $hotel->id, 'status' => RoomStatus::AVAILABLE]);
    $foreign = Room::factory()->create(['status' => RoomStatus::OCCUPIED]);
    foreach ([$occupied, $foreign] as $room) {
        Reservation::factory()->create(['room_id' => $room->id, 'status' => 'checked_in', 'check_in' => '2026-03-14', 'check_out' => '2026-03-16']);
    }
    $actor = User::factory()->create(['hotel_id' => $hotel->id, 'role' => UserRole::from($role)]);
    $response = $this->actingAs($actor, 'sanctum')->getJson($path)->assertOk();
    if ($role === 'receptionist') {
        $response->assertJsonPath('inHouse', 1)->assertJsonPath('occupancy.totalRooms', 2)
            ->assertJsonPath('occupancy.availableRooms', 1);
        expect((float) $response->json('occupancy.rate'))->toBe(50.0);
    } else {
        $response->assertJsonPath('kpis.roomsAvailable', 1)->assertJsonPath('kpis.activeReservationsToday', 1);
        expect((float) $response->json('kpis.occupancyPct'))->toBe(50.0);
    }
})->with([['admin', '/api/admin/dashboard/metrics'], ['manager', '/api/manager/dashboard'], ['receptionist', '/api/receptionist/dashboard']]);
