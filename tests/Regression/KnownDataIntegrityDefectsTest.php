<?php

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionStatus;
use App\Enums\RoomStatus;
use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;

it('B04 preserves paid financial history when hotel deletion is attempted', function () {
    $hotel = Hotel::factory()->create();
    $room = Room::factory()->create(['hotel_id' => $hotel->id]);
    $reservation = Reservation::factory()->create(['room_id' => $room->id, 'total_amount' => 100, 'payment_status' => PaymentStatus::PAID]);
    $payment = Payment::create(['reservation_id' => $reservation->id, 'amount' => 100, 'currency' => 'ETB',
        'method' => PaymentMethod::CHAPA, 'status' => PaymentTransactionStatus::PAID, 'transaction_reference' => 'history-test']);
    $this->actingAs(User::factory()->create(['role' => UserRole::SUPERADMIN]), 'sanctum')
        ->deleteJson("/api/super_admin/hotels/{$hotel->id}");
    $this->assertDatabaseHas('payments', ['id' => $payment->id, 'transaction_reference' => 'history-test', 'status' => 'paid']);
});

it('B09 leaves no orphan paid reservation when walk-in payment persistence fails', function () {
    $this->travelTo(now()->setDate(2026, 1, 10)->startOfDay());
    $hotel = Hotel::factory()->create();
    $actor = User::factory()->create(['role' => UserRole::RECEPTIONIST, 'hotel_id' => $hotel->id]);
    $room = Room::factory()->create(['hotel_id' => $hotel->id, 'status' => RoomStatus::AVAILABLE, 'price' => 100]);
    Payment::creating(function () {
        throw new RuntimeException('Injected payment persistence failure');
    });
    $response = $this->actingAs($actor, 'sanctum')->postJson('/api/receptionist/reservations', [
        'guestName' => 'Test Guest', 'guestEmail' => 'failure@example.test', 'roomNumber' => $room->id,
        'checkIn' => '2026-01-10', 'checkOut' => '2026-01-12', 'paymentMethod' => 'cash',
    ]);
    expect($response->status())->toBeGreaterThanOrEqual(400);
    expect(Reservation::count())->toBe(0)->and(Payment::count())->toBe(0);
});
