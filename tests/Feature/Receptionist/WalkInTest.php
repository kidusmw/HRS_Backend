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

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 1, 10)->startOfDay());
    $hotel = Hotel::factory()->create();
    $this->actor = User::factory()->create(['role' => UserRole::RECEPTIONIST, 'hotel_id' => $hotel->id]);
    $this->room = Room::factory()->create(['hotel_id' => $hotel->id, 'status' => RoomStatus::AVAILABLE, 'price' => 125.50]);
    $this->payload = ['guestName' => 'Test Guest', 'guestEmail' => 'guest@example.test', 'roomNumber' => $this->room->id, 'checkIn' => '2026-01-10', 'checkOut' => '2026-01-12', 'paymentMethod' => 'cash'];
    $this->actingAs($this->actor, 'sanctum');
});

it('records a confirmed walk-in and a corresponding payment', function (string $method, PaymentMethod $expected) {
    $this->postJson('/api/receptionist/reservations', array_replace($this->payload, ['paymentMethod' => $method]))->assertCreated();
    $reservation = Reservation::sole();
    $payment = Payment::sole();
    expect($reservation->room_id)->toBe($this->room->id)
        ->and($reservation->status)->toBe('confirmed')
        ->and($reservation->is_walk_in)->toBeTrue()
        ->and($reservation->total_amount)->toBe('251.00')
        ->and($reservation->payment_status)->toBe(PaymentStatus::PAID)
        ->and($payment->reservation_id)->toBe($reservation->id)
        ->and($payment->amount)->toBe('251.00')
        ->and($payment->method)->toBe($expected)
        ->and($payment->status)->toBe(PaymentTransactionStatus::PAID)
        ->and($payment->collected_by)->toBe($this->actor->id);
})->with([['cash', PaymentMethod::CASH], ['transfer', PaymentMethod::BANK_TRANSFER]]);

it('rejects an overlapping walk-in without recording payment or guest', function () {
    Reservation::factory()->create(['room_id' => $this->room->id, 'status' => 'confirmed', 'check_in' => '2026-01-11', 'check_out' => '2026-01-13']);
    $beforeUsers = User::count();
    $this->postJson('/api/receptionist/reservations', $this->payload)->assertUnprocessable();
    expect(Reservation::count())->toBe(1)->and(Payment::count())->toBe(0)
        ->and(User::count())->toBe($beforeUsers);
    $this->assertDatabaseMissing('users', ['email' => $this->payload['guestEmail']]);
});

it('rejects invalid walk-in inputs without creating financial records', function (array $changes, string $field) {
    $this->postJson('/api/receptionist/reservations', array_replace($this->payload, $changes))
        ->assertUnprocessable()->assertJsonValidationErrors([$field]);
    expect(Reservation::count())->toBe(0)->and(Payment::count())->toBe(0);
})->with([
    [['checkOut' => '2026-01-10'], 'checkOut'],
    [['checkIn' => '2026-01-09'], 'checkIn'],
    [['paymentMethod' => 'unknown'], 'paymentMethod'],
    [['guestName' => ''], 'guestName'],
]);

it('rejects a foreign hotel room', function () {
    $foreign = Room::factory()->create(['status' => RoomStatus::AVAILABLE]);
    $this->postJson('/api/receptionist/reservations', array_replace($this->payload, ['roomNumber' => $foreign->id]))->assertNotFound();
    expect(Reservation::count())->toBe(0)->and(Payment::count())->toBe(0);
});

it('rejects unavailable inventory', function () {
    $this->room->update(['status' => RoomStatus::MAINTENANCE]);
    $this->postJson('/api/receptionist/reservations', $this->payload)->assertUnprocessable();
    expect(Reservation::count())->toBe(0)->and(Payment::count())->toBe(0);
});
