<?php

use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\HotelSetting;
use App\Models\Reservation;
use App\Models\ReservationOverride;
use App\Models\Room;
use App\Models\User;

it('T14 preserves omitted boolean settings during a partial update', function () {
    $hotel = Hotel::factory()->create();
    $admin = User::factory()->create(['hotel_id' => $hotel->id, 'role' => UserRole::ADMIN]);
    HotelSetting::setValue($hotel->id, 'allow_online_booking', true);
    HotelSetting::setValue($hotel->id, 'email_notifications', true);
    $this->actingAs($admin, 'sanctum')->putJson('/api/admin/settings', ['checkInTime' => '14:00'])->assertOk();
    expect(HotelSetting::getValue($hotel->id, 'check_in_time'))->toBe('14:00')
        ->and(HotelSetting::getValue($hotel->id, 'allow_online_booking'))->toBeTrue()
        ->and(HotelSetting::getValue($hotel->id, 'email_notifications'))->toBeTrue();
});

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
