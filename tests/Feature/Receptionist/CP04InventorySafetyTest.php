<?php

use App\Enums\RoomStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Models\ReservationOverride;
use App\Models\Room;
use App\Models\User;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::preventStrayRequests();
    $this->travelTo(now()->setDate(2026, 1, 10)->startOfDay());
    $this->hotel = Hotel::factory()->create();
    $this->room = Room::factory()->create(['hotel_id' => $this->hotel->id, 'status' => RoomStatus::AVAILABLE]);
});

it('CP04 rejects reactivation into overlapping active inventory without changing either reservation', function (string $original, string $requested) {
    $actor = User::factory()->create(['role' => UserRole::MANAGER, 'hotel_id' => $this->hotel->id]);
    $old = Reservation::factory()->create([
        'room_id' => $this->room->id, 'status' => $original,
        'check_in' => '2026-01-10', 'check_out' => '2026-01-13',
    ]);
    $other = Reservation::factory()->create([
        'room_id' => $this->room->id, 'status' => 'confirmed',
        'check_in' => '2026-01-11', 'check_out' => '2026-01-14',
    ]);
    $before = [$old->fresh()->getRawOriginal(), $other->fresh()->getRawOriginal(), $this->room->fresh()->getRawOriginal(), AuditLog::count()];
    $this->withToken($actor->createToken('cp04-reactivate')->plainTextToken)
        ->postJson('/api/manager/overrides', ['booking_id' => $old->id, 'new_status' => $requested])
        ->assertUnprocessable();

    expect([$old->fresh()->getRawOriginal(), $other->fresh()->getRawOriginal(), $this->room->fresh()->getRawOriginal(), AuditLog::count()])->toBe($before)
        ->and(ReservationOverride::count())->toBe(0);
    Http::assertNothingSent();
})->with([
    ['cancelled', 'pending'],
    ['cancelled', 'confirmed'],
    ['cancelled', 'checked_in'],
    ['checked_out', 'confirmed'],
]);

it('CP04 permits a non-overlapping manager reinstatement under the existing override contract', function () {
    $actor = User::factory()->create(['role' => UserRole::MANAGER, 'hotel_id' => $this->hotel->id]);
    $old = Reservation::factory()->create([
        'room_id' => $this->room->id, 'status' => 'cancelled',
        'check_in' => '2026-01-10', 'check_out' => '2026-01-12',
    ]);
    $other = Reservation::factory()->create([
        'room_id' => $this->room->id, 'status' => 'confirmed',
        'check_in' => '2026-01-14', 'check_out' => '2026-01-16',
    ]);
    $before = $other->fresh()->getRawOriginal();
    $this->withToken($actor->createToken('cp04-reactivate-control')->plainTextToken)
        ->postJson('/api/manager/overrides', ['booking_id' => $old->id, 'new_status' => 'confirmed'])
        ->assertCreated();

    expect($old->fresh()->status)->toBe('confirmed')
        ->and($other->fresh()->getRawOriginal())->toBe($before)
        ->and(ReservationOverride::sole()->reservation_id)->toBe($old->id);
    $this->assertDatabaseHas('audit_logs', ['action' => 'reservation.override', 'user_id' => $actor->id]);
    Http::assertNothingSent();
});

it('CP04 rejects check-in when another guest remains checked in even beyond their scheduled checkout', function () {
    $actor = User::factory()->create(['role' => UserRole::RECEPTIONIST, 'hotel_id' => $this->hotel->id]);
    $this->room->update(['status' => RoomStatus::OCCUPIED]);
    $occupant = Reservation::factory()->create([
        'room_id' => $this->room->id, 'status' => 'checked_in',
        'check_in' => '2026-01-06', 'check_out' => '2026-01-09',
    ]);
    $arrival = Reservation::factory()->create([
        'room_id' => $this->room->id, 'status' => 'confirmed',
        'check_in' => '2026-01-10', 'check_out' => '2026-01-12',
    ]);
    $before = [$arrival->fresh()->getRawOriginal(), $occupant->fresh()->getRawOriginal(), $this->room->fresh()->getRawOriginal(), AuditLog::count()];
    $this->withToken($actor->createToken('cp04-occupancy')->plainTextToken)
        ->patchJson("/api/receptionist/reservations/{$arrival->id}/check-in")
        ->assertUnprocessable();

    expect([$arrival->fresh()->getRawOriginal(), $occupant->fresh()->getRawOriginal(), $this->room->fresh()->getRawOriginal(), AuditLog::count()])->toBe($before);
    Http::assertNothingSent();
});

it('CP04 rejects check-in into maintenance or unavailable inventory', function (RoomStatus $status) {
    $actor = User::factory()->create(['role' => UserRole::RECEPTIONIST, 'hotel_id' => $this->hotel->id]);
    $this->room->update(['status' => $status]);
    $arrival = Reservation::factory()->create([
        'room_id' => $this->room->id, 'status' => 'confirmed',
        'check_in' => '2026-01-10', 'check_out' => '2026-01-12',
    ]);
    $before = [$arrival->fresh()->getRawOriginal(), $this->room->fresh()->getRawOriginal(), AuditLog::count()];
    $this->withToken($actor->createToken('cp04-room-block')->plainTextToken)
        ->patchJson("/api/receptionist/reservations/{$arrival->id}/check-in")
        ->assertUnprocessable();

    expect([$arrival->fresh()->getRawOriginal(), $this->room->fresh()->getRawOriginal(), AuditLog::count()])->toBe($before);
    Http::assertNothingSent();
})->with([RoomStatus::MAINTENANCE, RoomStatus::UNAVAILABLE]);
