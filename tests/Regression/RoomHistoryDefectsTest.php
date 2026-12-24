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

it('B04 preserves paid history and checked-in inventory during room deletion', function (string $status) {
    $this->travelTo(now()->setDate(2026, 1, 10)->startOfDay());
    $hotel = Hotel::factory()->create();
    $actor = User::factory()->create(['role' => UserRole::ADMIN, 'hotel_id' => $hotel->id]);
    $room = Room::factory()->create(['hotel_id' => $hotel->id, 'price' => 100,
        'status' => $status === 'checked_in' ? RoomStatus::OCCUPIED : RoomStatus::AVAILABLE]);
    $reservation = Reservation::factory()->create(['room_id' => $room->id, 'status' => $status,
        'check_in' => $status === 'checked_in' ? '2026-01-09' : '2026-01-01',
        'check_out' => $status === 'checked_in' ? '2026-01-11' : '2026-01-03',
        'total_amount' => 200, 'payment_status' => PaymentStatus::PAID]);
    $payment = Payment::create(['reservation_id' => $reservation->id, 'amount' => 200, 'currency' => 'ETB',
        'method' => PaymentMethod::CHAPA, 'status' => PaymentTransactionStatus::PAID,
        'transaction_reference' => 'room-history', 'paid_at' => now()->subDay()]);
    $response = $this->actingAs($actor, 'sanctum')->deleteJson("/api/admin/rooms/{$room->id}");
    expect($response->status())->toBeIn([200, 204, 409, 422]);
    $this->assertDatabaseHas('payments', ['id' => $payment->id, 'reservation_id' => $reservation->id,
        'transaction_reference' => 'room-history', 'status' => 'paid', 'amount' => 200, 'currency' => 'ETB']);
    $this->assertDatabaseHas('reservations', ['id' => $reservation->id, 'room_id' => $room->id, 'status' => $status]);
    if ($status === 'checked_in') {
        expect($response->status())->toBeIn([409, 422]);
        expect($room->fresh()->status)->toBe(RoomStatus::OCCUPIED);
    }
})->with(['historical' => ['checked_out'], 'in-house' => ['checked_in']]);
