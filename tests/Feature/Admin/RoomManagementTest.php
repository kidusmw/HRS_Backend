<?php

use App\Enums\RoomStatus;
use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;

beforeEach(function () {
    $this->hotel = Hotel::factory()->create();
    $this->actingAs(User::factory()->create(['role' => UserRole::ADMIN, 'hotel_id' => $this->hotel->id]), 'sanctum');
});

it('creates the requested number of rooms in the administrator hotel', function () {
    $this->postJson('/api/admin/rooms', ['type' => 'Suite', 'price' => 200, 'capacity' => 3])
        ->assertCreated()->assertJsonPath('count', 3);
    expect(Room::count())->toBe(3)
        ->and(Room::where('hotel_id', $this->hotel->id)->where('type', 'Suite')->where('price', 200)->count())->toBe(3);
});

it('rejects invalid room inputs without creating rooms', function (array $changes, string $field) {
    $this->postJson('/api/admin/rooms', array_replace(['type' => 'Suite', 'price' => 200, 'capacity' => 1], $changes))
        ->assertUnprocessable()->assertJsonValidationErrors([$field]);
    expect(Room::count())->toBe(0);
})->with([[['price' => -1], 'price'], [['capacity' => 0], 'capacity'], [['capacity' => 101], 'capacity']]);

it('lists only rooms belonging to the administrator hotel', function () {
    $own = Room::factory()->create(['hotel_id' => $this->hotel->id]);
    Room::factory()->create();
    $this->getJson('/api/admin/rooms')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $own->id);
});

it('denies reading changing or deleting another hotel room', function () {
    $foreign = Room::factory()->create(['price' => 100]);
    $url = "/api/admin/rooms/{$foreign->id}";
    $this->getJson($url)->assertNotFound();
    $this->putJson($url, ['price' => 50])->assertNotFound();
    $this->deleteJson($url)->assertNotFound();
    expect((float) $foreign->fresh()->price)->toBe(100.0);
});

it('protects a room with a current confirmed reservation from deletion', function () {
    $room = Room::factory()->create(['hotel_id' => $this->hotel->id, 'status' => RoomStatus::AVAILABLE]);
    Reservation::factory()->create(['room_id' => $room->id, 'status' => 'confirmed', 'check_in' => now()->toDateString(), 'check_out' => now()->addDays(2)->toDateString()]);
    $this->deleteJson("/api/admin/rooms/{$room->id}")->assertUnprocessable();
    $this->assertModelExists($room);
});
