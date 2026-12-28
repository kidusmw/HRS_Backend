<?php

use App\Enums\PaymentStatus;
use App\Enums\RoomStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Hotel;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::preventStrayRequests();
    $this->travelTo(now()->setDate(2026, 1, 10)->startOfDay());
    $hotel = Hotel::factory()->create();
    $actor = User::factory()->create(['role' => UserRole::RECEPTIONIST, 'hotel_id' => $hotel->id]);
    $this->room = Room::factory()->create([
        'hotel_id' => $hotel->id, 'status' => RoomStatus::AVAILABLE, 'price' => '100.13',
    ]);
    $this->withToken($actor->createToken('cp04-calendar-boundary')->plainTextToken);
    $this->payload = [
        'guestName' => 'Calendar Boundary Guest', 'roomNumber' => $this->room->id, 'paymentMethod' => 'cash',
    ];
});

it('COM-01 preserves supplied calendar labels and exact supported monetary totals', function (string $checkIn, string $checkOut, string $inDate, string $outDate, string $price, int $nights, string $total) {
    $this->room->update(['price' => $price]);

    $this->postJson('/api/receptionist/reservations', $this->payload + [
        'checkIn' => $checkIn, 'checkOut' => $checkOut,
    ])->assertCreated();

    $reservation = Reservation::sole();
    $payment = Payment::sole();
    expect($reservation->check_in->toDateString())->toBe($inDate)
        ->and($reservation->check_out->toDateString())->toBe($outDate)
        ->and($reservation->total_amount)->toBe($total)
        ->and($payment->amount)->toBe($total)
        ->and($payment->reservation_id)->toBe($reservation->id)
        ->and($payment->meta['nights'])->toBe($nights)
        ->and($reservation->payment_status)->toBe(PaymentStatus::PAID)
        ->and(AuditLog::where('action', 'reservation.walk_in.created')->count())->toBe(1);
    Http::assertNothingSent();
})->with([
    'different timestamp offsets retain calendar labels' => ['2026-01-10T23:30:00-05:00', '2026-01-11T00:30:00+03:00', '2026-01-10', '2026-01-11', '100.13', 1, '100.13'],
    'one minor unit across three nights' => ['2026-01-10', '2026-01-13', '2026-01-10', '2026-01-13', '0.01', 3, '0.03'],
    'maximum supported decimal total' => ['2026-01-10', '2026-01-11', '2026-01-10', '2026-01-11', '99999999.99', 1, '99999999.99'],
]);

it('COM-01 rejects invalid calendar or overflowing totals without partial persistence', function (string $checkIn, string $checkOut, string $price, ?string $field) {
    $this->room->update(['price' => $price]);
    $snapshot = fn () => [
        User::orderBy('id')->get()->map->getRawOriginal()->all(),
        Reservation::orderBy('id')->get()->map->getRawOriginal()->all(),
        Payment::orderBy('id')->get()->map->getRawOriginal()->all(),
        AuditLog::orderBy('id')->get()->map->getRawOriginal()->all(),
        $this->room->fresh()->getRawOriginal(),
    ];
    $before = $snapshot();

    $response = $this->postJson('/api/receptionist/reservations', $this->payload + [
        'checkIn' => $checkIn, 'checkOut' => $checkOut,
    ])->assertUnprocessable();

    if ($field !== null) {
        $response->assertJsonValidationErrors($field);
    } else {
        $response->assertJsonPath('message', 'Room price or stay total is outside the supported monetary range');
    }

    expect($snapshot())->toBe($before);
    Http::assertNothingSent();
})->with([
    'past calendar date even when instant is today' => ['2026-01-09T23:30:00-05:00', '2026-01-11', '100.13', 'checkIn'],
    'same date with differing offsets' => ['2026-01-10T09:00:00+03:00', '2026-01-10T18:00:00-05:00', '100.13', 'checkOut'],
    'invalid calendar date' => ['2026-02-30', '2026-03-02', '100.13', 'checkIn'],
    'total exceeds supported decimal range' => ['2026-01-10', '2026-01-12', '99999999.99', null],
]);
