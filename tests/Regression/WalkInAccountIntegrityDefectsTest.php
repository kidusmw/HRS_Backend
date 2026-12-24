<?php

use App\Enums\RoomStatus;
use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 1, 10)->startOfDay());
    $hotel = Hotel::factory()->create();
    $actor = User::factory()->create(['role' => UserRole::RECEPTIONIST, 'hotel_id' => $hotel->id]);
    $room = Room::factory()->create(['hotel_id' => $hotel->id, 'price' => 100, 'status' => RoomStatus::AVAILABLE]);
    $this->payload = ['guestName' => 'Walk-in Name', 'guestPhone' => '+251911000082',
        'guestEmail' => 'collision@example.test', 'roomNumber' => $room->id,
        'checkIn' => '2026-01-10', 'checkOut' => '2026-01-12', 'paymentMethod' => 'cash'];
    $this->actingAs($actor, 'sanctum');
});

it('T18 does not mutate a foreign staff account when recording a walk-in', function (UserRole $role) {
    $victim = User::factory()->create(['role' => $role, 'hotel_id' => Hotel::factory()->create()->id,
        'email' => $this->payload['guestEmail'], 'name' => 'Original Staff', 'phone_number' => '+251911000081']);
    $before = $victim->getRawOriginal();
    $response = $this->postJson('/api/receptionist/reservations', $this->payload);
    expect($response->status())->toBeIn([201, 409, 422]);
    // No account mutation or association of a privileged staff account as the guest.
    expect($victim->fresh()->getRawOriginal())->toBe($before);
    expect(Reservation::where('user_id', $victim->id)->count())->toBe(0);
    if ($response->status() !== 201) {
        $this->assertDatabaseCount('reservations', 0);
        $this->assertDatabaseCount('payments', 0);
    }
})->with([UserRole::ADMIN, UserRole::MANAGER]);

it('T18 does not grant email verification merely from a walk-in contact address', function () {
    $this->postJson('/api/receptionist/reservations', $this->payload)->assertCreated();
    $this->assertDatabaseCount('reservations', 1);
    $this->assertDatabaseCount('payments', 1);
    expect(User::where('email', $this->payload['guestEmail'])->whereNotNull('email_verified_at')->count())->toBe(0);
});
