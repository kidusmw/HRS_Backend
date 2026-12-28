<?php

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionStatus;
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
    $this->assertDatabaseHas('payments', ['id' => $payment->id, 'reservation_id' => $reservation->id, 'transaction_reference' => 'history-test', 'status' => 'paid']);
    $this->assertDatabaseHas('reservations', ['id' => $reservation->id, 'room_id' => $room->id]);
});
