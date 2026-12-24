<?php

use App\Enums\RoomStatus;
use App\Models\Hotel;
use App\Models\Room;

it('searches hotels and sorts by the minimum available room price', function () {
    $a = Hotel::factory()->create(['name' => 'Synthetic Alpha', 'city' => 'Test City']);
    $b = Hotel::factory()->create(['name' => 'Synthetic Beta', 'city' => 'Test City']);
    Hotel::factory()->create(['name' => 'Unrelated Hotel', 'city' => 'Other City']);
    Room::factory()->create(['hotel_id' => $a->id, 'price' => 200, 'status' => RoomStatus::AVAILABLE]);
    Room::factory()->create(['hotel_id' => $a->id, 'price' => 10, 'status' => RoomStatus::MAINTENANCE]);
    Room::factory()->create(['hotel_id' => $b->id, 'price' => 100, 'status' => RoomStatus::AVAILABLE]);
    $data = $this->getJson('/api/customer/hotels?search=Synthetic&city=Test%20City&sort=price-asc')
        ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 2)->json('data');
    expect(array_column($data, 'id'))->toBe([(string) $b->id, (string) $a->id])
        ->and((float) $data[0]['priceFrom'])->toBe(100.0)
        ->and((float) $data[1]['priceFrom'])->toBe(200.0);
});

it('shows the cheapest available room of each type without including maintenance rooms', function () {
    $hotel = Hotel::factory()->create();
    foreach ([200, 150] as $price) {
        Room::factory()->create(['hotel_id' => $hotel->id, 'type' => 'Standard', 'price' => $price, 'status' => RoomStatus::AVAILABLE]);
    }
    Room::factory()->create(['hotel_id' => $hotel->id, 'type' => 'Standard', 'price' => 10, 'status' => RoomStatus::MAINTENANCE]);
    $data = $this->getJson("/api/customer/hotels/{$hotel->id}")->assertOk()->assertJsonPath('id', $hotel->id)
        ->assertJsonCount(1, 'roomTypes')->assertJsonPath('roomTypes.0.type', 'Standard')->json();
    expect((float) $data['roomTypes'][0]['priceFrom'])->toBe(150.0);
    $this->getJson('/api/customer/hotels/'.($hotel->id + 100000))->assertNotFound();
});
