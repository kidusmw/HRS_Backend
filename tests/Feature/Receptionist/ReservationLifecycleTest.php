<?php

use App\Enums\RoomStatus;
use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 1, 10)->startOfDay());
    $this->hotel = Hotel::factory()->create();
    $this->room = Room::factory()->create(['hotel_id' => $this->hotel->id, 'status' => RoomStatus::AVAILABLE]);
    $this->actor = User::factory()->create(['role' => UserRole::RECEPTIONIST, 'hotel_id' => $this->hotel->id]);
    $this->actingAs($this->actor, 'sanctum');
});

it('completes a pending reservation through confirmation, check-in and checkout', function () {
    $reservation = Reservation::factory()->create(['room_id' => $this->room->id, 'status' => 'pending', 'check_in' => '2026-01-10', 'check_out' => '2026-01-12']);
    $url = "/api/receptionist/reservations/{$reservation->id}";
    $this->patchJson("$url/confirm")->assertOk();
    expect($reservation->fresh()->status)->toBe('confirmed');
    $this->patchJson("$url/check-in")->assertOk();
    expect($reservation->fresh()->status)->toBe('checked_in')
        ->and($this->room->fresh()->status)->toBe(RoomStatus::OCCUPIED);
    $this->travel(2)->days();
    $this->patchJson("$url/check-out")->assertOk();
    expect($reservation->fresh()->status)->toBe('checked_out')
        ->and($this->room->fresh()->status)->toBe(RoomStatus::MAINTENANCE);
    $this->assertDatabaseHas('audit_logs', ['action' => 'reservation.checked_out', 'user_id' => $this->actor->id]);
});

it('rejects invalid transitions without changing the reservation or room', function (string $status, string $action) {
    $reservation = Reservation::factory()->create(['room_id' => $this->room->id, 'status' => $status, 'check_in' => '2026-01-10', 'check_out' => '2026-01-12']);
    $this->patchJson("/api/receptionist/reservations/{$reservation->id}/$action")->assertUnprocessable();
    expect($reservation->fresh()->status)->toBe($status)
        ->and($this->room->fresh()->status)->toBe(RoomStatus::AVAILABLE);
})->with([
    ['confirmed', 'confirm'], ['cancelled', 'confirm'], ['checked_in', 'cancel'],
    ['checked_out', 'cancel'], ['pending', 'check-in'], ['cancelled', 'check-in'],
    ['confirmed', 'check-out'], ['checked_out', 'check-out'],
]);

it('permits cancellation of pending or confirmed reservations', function (string $status) {
    $reservation = Reservation::factory()->create(['room_id' => $this->room->id, 'status' => $status]);
    $this->patchJson("/api/receptionist/reservations/{$reservation->id}/cancel")->assertOk();
    expect($reservation->fresh()->status)->toBe('cancelled');
})->with(['pending', 'confirmed']);

it('rejects early check-in', function () {
    $reservation = Reservation::factory()->create(['room_id' => $this->room->id, 'status' => 'confirmed', 'check_in' => '2026-01-11', 'check_out' => '2026-01-12']);
    $this->patchJson("/api/receptionist/reservations/{$reservation->id}/check-in")->assertUnprocessable();
    expect($reservation->fresh()->status)->toBe('confirmed');
});

it('denies transitions on another hotel reservation', function (string $action, string $status) {
    $reservation = Reservation::factory()->create(['status' => $status]);
    $this->patchJson("/api/receptionist/reservations/{$reservation->id}/$action")->assertNotFound();
    expect($reservation->fresh()->status)->toBe($status);
})->with([['confirm', 'pending'], ['cancel', 'pending'], ['check-in', 'confirmed'], ['check-out', 'checked_in']]);
