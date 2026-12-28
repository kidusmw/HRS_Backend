<?php

use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Models\ReservationOverride;
use App\Models\Room;
use App\Models\User;

it('T15 rolls back a reservation override when audit record persistence fails', function () {
    $hotel = Hotel::factory()->create();
    $manager = User::factory()->create(['hotel_id' => $hotel->id, 'role' => UserRole::MANAGER]);
    $reservation = Reservation::factory()->create(['room_id' => Room::factory()->create(['hotel_id' => $hotel->id])->id, 'status' => 'pending']);
    $attempted = false;
    ReservationOverride::creating(function () use (&$attempted) {
        $attempted = true;
        throw new RuntimeException('Synthetic override persistence failure');
    });
    $response = $this->actingAs($manager, 'sanctum')->postJson('/api/manager/overrides', [
        'booking_id' => $reservation->id, 'new_status' => 'cancelled']);
    expect($attempted)->toBeTrue();
    $response->assertStatus(500);
    expect($reservation->fresh()->status)->toBe('pending');
    $this->assertDatabaseCount('reservation_overrides', 0);
});
