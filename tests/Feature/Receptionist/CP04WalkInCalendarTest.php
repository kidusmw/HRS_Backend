<?php

use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionStatus;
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
    $this->withToken($actor->createToken('cp04-calendar')->plainTextToken);
    $this->payload = [
        'guestName' => 'Calendar Guest', 'roomNumber' => $this->room->id, 'paymentMethod' => 'cash',
    ];
});

it('COM-01 rejects nonpositive calendar stays without persisting business records', function (string $checkIn, string $checkOut) {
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
    ]);

    expect($snapshot())->toBe($before);
    $response->assertUnprocessable()->assertJsonValidationErrors('checkOut');
    Http::assertNothingSent();
})->with([
    'same calendar day timestamps' => ['2026-01-10 09:00:00', '2026-01-10 18:00:00'],
    'identical calendar dates' => ['2026-01-10', '2026-01-10'],
    'reversed calendar dates' => ['2026-01-12', '2026-01-11'],
]);

it('COM-01 prices walk-ins by whole calendar nights and preserves matching financial records', function (string $checkIn, string $checkOut, string $inDate, string $outDate, int $nights, string $total) {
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
        ->and($payment->currency)->toBe('ETB')
        ->and($payment->status)->toBe(PaymentTransactionStatus::PAID)
        ->and($reservation->payment_status)->toBe(PaymentStatus::PAID)
        ->and($payment->meta['nights'])->toEqual($nights)
        ->and($reservation->user->active)->toBeFalse()
        ->and($reservation->user->email_verified_at)->toBeNull()
        ->and(AuditLog::where('action', 'reservation.walk_in.created')->count())->toBe(1);
    Http::assertNothingSent();
})->with([
    'one night with fractional elapsed duration' => ['2026-01-10 06:00:00', '2026-01-11 18:00:00', '2026-01-10', '2026-01-11', 1, '100.13'],
    'two nights with fractional elapsed duration' => ['2026-01-10 18:00:00', '2026-01-12 06:00:00', '2026-01-10', '2026-01-12', 2, '200.26'],
    'one date-only night' => ['2026-01-10', '2026-01-11', '2026-01-10', '2026-01-11', 1, '100.13'],
    'three date-only nights' => ['2026-01-10', '2026-01-13', '2026-01-10', '2026-01-13', 3, '300.39'],
]);
