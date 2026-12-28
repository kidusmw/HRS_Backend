<?php

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionStatus;
use App\Enums\RoomStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Hotel;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\ReservationOverride;
use App\Models\Room;
use App\Models\User;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::preventStrayRequests();
    $this->travelTo(now()->setDate(2026, 1, 10)->startOfDay());
    $this->hotel = Hotel::factory()->create();
    $this->actor = User::factory()->create(['role' => UserRole::RECEPTIONIST, 'hotel_id' => $this->hotel->id]);
    $this->room = Room::factory()->create(['hotel_id' => $this->hotel->id, 'status' => RoomStatus::AVAILABLE, 'price' => '100.00']);
});

it('B09 rolls back guest, reservation and payment when required walk-in audit persistence fails', function () {
    $token = $this->actor->createToken('cp04-walkin')->plainTextToken;
    $before = [
        User::orderBy('id')->get()->map->getRawOriginal()->all(),
        $this->room->fresh()->getRawOriginal(),
        AuditLog::orderBy('id')->get()->map->getRawOriginal()->all(),
    ];
    $attempted = false;
    AuditLog::creating(function (AuditLog $log) use (&$attempted) {
        if ($log->action === 'reservation.walk_in.created') {
            $attempted = true;
            throw new RuntimeException('Synthetic walk-in audit failure');
        }
    });

    $this->withToken($token)->postJson('/api/receptionist/reservations', [
        'guestName' => 'Synthetic Guest', 'roomNumber' => $this->room->id,
        'checkIn' => '2026-01-10', 'checkOut' => '2026-01-12', 'paymentMethod' => 'cash',
    ])->assertServerError();

    expect($attempted)->toBeTrue()
        ->and(Reservation::count())->toBe(0)
        ->and(Payment::count())->toBe(0)
        ->and([
            User::orderBy('id')->get()->map->getRawOriginal()->all(),
            $this->room->fresh()->getRawOriginal(),
            AuditLog::orderBy('id')->get()->map->getRawOriginal()->all(),
        ])->toBe($before);
    Http::assertNothingSent();
});

it('T15 rolls back override and reservation when required audit persistence fails', function () {
    $manager = User::factory()->create(['role' => UserRole::MANAGER, 'hotel_id' => $this->hotel->id]);
    $reservation = Reservation::factory()->create(['room_id' => $this->room->id, 'status' => 'pending']);
    $before = $reservation->fresh()->getRawOriginal();
    $auditBefore = AuditLog::count();
    $attempted = false;
    AuditLog::creating(function (AuditLog $log) use (&$attempted) {
        if ($log->action === 'reservation.override') {
            $attempted = true;
            throw new RuntimeException('Synthetic override audit failure');
        }
    });

    $this->withToken($manager->createToken('cp04-override')->plainTextToken)
        ->postJson('/api/manager/overrides', ['booking_id' => $reservation->id, 'new_status' => 'cancelled'])
        ->assertServerError();

    expect($attempted)->toBeTrue()
        ->and($reservation->fresh()->getRawOriginal())->toBe($before)
        ->and(ReservationOverride::count())->toBe(0)
        ->and(AuditLog::count())->toBe($auditBefore);
    Http::assertNothingSent();
});

it('T15 rolls back reservation and room changes when a receptionist transition cannot be audited', function (string $action, string $initial, RoomStatus $roomStatus, string $event) {
    $this->room->update(['status' => $roomStatus]);
    $reservation = Reservation::factory()->create([
        'room_id' => $this->room->id, 'status' => $initial,
        'check_in' => '2026-01-10', 'check_out' => '2026-01-12',
        'total_amount' => '200.00', 'payment_status' => PaymentStatus::PAID,
    ]);
    $payment = Payment::create([
        'reservation_id' => $reservation->id, 'amount' => '200.00', 'currency' => 'ETB',
        'method' => PaymentMethod::CASH, 'status' => PaymentTransactionStatus::PAID,
        'transaction_reference' => 'cp04-transition-capture',
    ]);
    $before = [$reservation->fresh()->getRawOriginal(), $this->room->fresh()->getRawOriginal(), $payment->fresh()->getRawOriginal(), AuditLog::count()];
    $attempted = false;
    AuditLog::creating(function (AuditLog $log) use (&$attempted, $event) {
        if ($log->action === $event) {
            $attempted = true;
            throw new RuntimeException('Synthetic transition audit failure');
        }
    });
    $this->withToken($this->actor->createToken('cp04-transition')->plainTextToken)
        ->patchJson("/api/receptionist/reservations/{$reservation->id}/{$action}")
        ->assertServerError();

    expect($attempted)->toBeTrue()
        ->and([$reservation->fresh()->getRawOriginal(), $this->room->fresh()->getRawOriginal(), $payment->fresh()->getRawOriginal(), AuditLog::count()])->toBe($before);
    Http::assertNothingSent();
})->with([
    ['confirm', 'pending', RoomStatus::AVAILABLE, 'reservation.confirmed'],
    ['cancel', 'confirmed', RoomStatus::AVAILABLE, 'reservation.cancelled'],
    ['check-in', 'confirmed', RoomStatus::AVAILABLE, 'reservation.checked_in'],
    ['check-out', 'checked_in', RoomStatus::OCCUPIED, 'reservation.checked_out'],
]);
