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

it('VER-04 restores reservation, room, override, audit and payment on a manager occupancy audit failure', function (string $initial, string $target, RoomStatus $initialRoom, RoomStatus $targetRoom) {
    Http::preventStrayRequests();
    $this->travelTo(now()->setDate(2026, 1, 10)->startOfDay());
    $hotel = Hotel::factory()->create();
    $manager = User::factory()->create(['role' => UserRole::MANAGER, 'hotel_id' => $hotel->id]);
    $room = Room::factory()->create(['hotel_id' => $hotel->id, 'status' => $initialRoom]);
    $reservation = Reservation::factory()->create([
        'room_id' => $room->id, 'status' => $initial,
        'check_in' => '2026-01-10', 'check_out' => '2026-01-12',
        'total_amount' => '200.00', 'payment_status' => PaymentStatus::PAID,
    ]);
    $payment = Payment::create([
        'reservation_id' => $reservation->id, 'amount' => '200.00', 'currency' => 'ETB',
        'method' => PaymentMethod::CASH, 'status' => PaymentTransactionStatus::PAID,
        'transaction_reference' => 'cp04-override-occupancy-capture',
    ]);
    $snapshot = fn () => [
        $reservation->fresh()->getRawOriginal(),
        $room->fresh()->getRawOriginal(),
        $payment->fresh()->getRawOriginal(),
        ReservationOverride::orderBy('id')->get()->map->getRawOriginal()->all(),
        AuditLog::orderBy('id')->get()->map->getRawOriginal()->all(),
    ];
    $before = $snapshot();
    $observed = null;
    AuditLog::creating(function (AuditLog $log) use (&$observed, $reservation, $room) {
        if ($log->action === 'reservation.override') {
            $observed = [
                $reservation->fresh()->status,
                $room->fresh()->status,
                ReservationOverride::where('reservation_id', $reservation->id)->count(),
            ];
            throw new RuntimeException('Synthetic occupancy override audit failure');
        }
    });

    $this->withToken($manager->createToken('cp04-occupancy-rollback')->plainTextToken)
        ->postJson('/api/manager/overrides', ['booking_id' => $reservation->id, 'new_status' => $target])
        ->assertServerError();

    expect($observed)->toBe([$target, $targetRoom, 1])
        ->and($snapshot())->toBe($before);
    Http::assertNothingSent();
})->with([
    'enter occupancy' => ['confirmed', 'checked_in', RoomStatus::AVAILABLE, RoomStatus::OCCUPIED],
    'leave occupancy by checkout' => ['checked_in', 'checked_out', RoomStatus::OCCUPIED, RoomStatus::MAINTENANCE],
    'leave occupancy by cancellation' => ['checked_in', 'cancelled', RoomStatus::OCCUPIED, RoomStatus::MAINTENANCE],
]);
