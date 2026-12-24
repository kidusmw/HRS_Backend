<?php

use App\Models\Hotel;
use App\Models\Reservation;
use App\Models\Review;
use App\Models\Room;
use App\Models\User;

beforeEach(function () {
    $this->hotel = Hotel::factory()->create();
    $this->room = Room::factory()->create(['hotel_id' => $this->hotel->id]);
    $this->customer = User::factory()->create();
    $this->payload = ['hotel_id' => $this->hotel->id, 'rating' => 4, 'review' => 'Synthetic stay review'];
});

it('allows a completed stay to be reviewed once', function () {
    Reservation::factory()->create(['room_id' => $this->room->id, 'user_id' => $this->customer->id, 'status' => 'checked_out']);
    $this->actingAs($this->customer, 'sanctum')->postJson('/api/customer/reviews', $this->payload)->assertCreated();
    $review = Review::sole();
    expect($review->user_id)->toBe($this->customer->id)->and($review->hotel_id)->toBe($this->hotel->id)
        ->and($review->rating)->toBe(4);
    $this->postJson('/api/customer/reviews', $this->payload)->assertUnprocessable()->assertJsonValidationErrors('hotel_id');
    $this->assertDatabaseCount('reviews', 1);
});

it('requires the reviewing customer to have completed a stay at that hotel', function (string $case) {
    $room = $case === 'other hotel' ? Room::factory()->create() : $this->room;
    $user = $case === 'other customer' ? User::factory()->create() : $this->customer;
    Reservation::factory()->create(['room_id' => $room->id, 'user_id' => $user->id,
        'status' => $case === 'unfinished' ? 'confirmed' : 'checked_out']);
    $this->actingAs($this->customer, 'sanctum')->postJson('/api/customer/reviews', $this->payload)
        ->assertUnprocessable()->assertJsonValidationErrors('hotel_id');
    $this->assertDatabaseCount('reviews', 0);
})->with(['other hotel', 'other customer', 'unfinished']);

it('validates review ratings even for an eligible customer', function (int $rating) {
    Reservation::factory()->create(['room_id' => $this->room->id, 'user_id' => $this->customer->id, 'status' => 'checked_out']);
    $this->actingAs($this->customer, 'sanctum')->postJson('/api/customer/reviews', array_replace($this->payload, ['rating' => $rating]))
        ->assertUnprocessable()->assertJsonValidationErrors('rating');
    $this->assertDatabaseCount('reviews', 0);
})->with([0, 6]);

it('exposes only the requested hotel public reviews and only the signed-in customer private reviews', function () {
    $otherHotel = Hotel::factory()->create();
    $otherUser = User::factory()->create();
    $own = Review::create($this->payload + ['user_id' => $this->customer->id]);
    Review::create(['hotel_id' => $otherHotel->id, 'user_id' => $otherUser->id, 'rating' => 5, 'review' => 'Other hotel']);
    Review::create(['hotel_id' => $this->hotel->id, 'user_id' => $otherUser->id, 'rating' => 3, 'review' => 'Other customer']);
    $this->getJson("/api/customer/hotels/{$this->hotel->id}/reviews")->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonMissing(['comment' => 'Other hotel']);
    $this->actingAs($this->customer, 'sanctum')->getJson('/api/customer/reviews/mine')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', (string) $own->id);
});

it('requires authentication to create or list private reviews', function () {
    $this->postJson('/api/customer/reviews', $this->payload)->assertUnauthorized();
    $this->getJson('/api/customer/reviews/mine')->assertUnauthorized();
    $this->assertDatabaseCount('reviews', 0);
});
