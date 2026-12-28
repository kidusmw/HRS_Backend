<?php

use App\Enums\RoomStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Models\ReservationOverride;
use App\Models\Room;
use App\Models\User;

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 1, 10)->startOfDay());
    $this->hotel = Hotel::factory()->create();
    $this->room = Room::factory()->create(['hotel_id' => $this->hotel->id, 'status' => RoomStatus::AVAILABLE, 'price' => '100.00']);
});

it('CP04 synchronizes physical room status when a manager overrides a guest stay', function (string $initial, string $target, RoomStatus $before, RoomStatus $after) {
    $this->room->update(['status' => $before]);
    $actor = User::factory()->create(['role' => UserRole::MANAGER, 'hotel_id' => $this->hotel->id]);
    $reservation = Reservation::factory()->create([
        'room_id' => $this->room->id, 'status' => $initial,
        'check_in' => '2026-01-10', 'check_out' => '2026-01-12',
    ]);
    $this->withToken($actor->createToken('override-occupancy')->plainTextToken)
        ->postJson('/api/manager/overrides', ['booking_id' => $reservation->id, 'new_status' => $target])->assertCreated();

    expect($reservation->fresh()->status)->toBe($target)
        ->and($this->room->fresh()->status)->toBe($after)
        ->and(ReservationOverride::sole()->reservation_id)->toBe($reservation->id);
    $this->assertDatabaseHas('audit_logs', ['action' => 'reservation.override', 'user_id' => $actor->id]);
})->with([
    ['confirmed', 'checked_in', RoomStatus::AVAILABLE, RoomStatus::OCCUPIED],
    ['checked_in', 'checked_out', RoomStatus::OCCUPIED, RoomStatus::MAINTENANCE],
    ['checked_in', 'cancelled', RoomStatus::OCCUPIED, RoomStatus::MAINTENANCE],
]);

it('CP04 denies administrator status edits that would contradict physical occupancy', function (bool $occupied, string $target) {
    $actor = User::factory()->create(['role' => UserRole::ADMIN, 'hotel_id' => $this->hotel->id]);
    if ($occupied) {
        $this->room->update(['status' => RoomStatus::OCCUPIED]);
        Reservation::factory()->create([
            'room_id' => $this->room->id, 'status' => 'checked_in',
            'check_in' => '2026-01-07', 'check_out' => '2026-01-09',
        ]);
    }

    $before = [$this->room->fresh()->getRawOriginal(), Reservation::orderBy('id')->get()->map->getRawOriginal()->all(), AuditLog::count()];
    $this->withToken($actor->createToken('admin-occupancy')->plainTextToken)
        ->putJson("/api/admin/rooms/{$this->room->id}", ['status' => $target, 'price' => 150])
        ->assertUnprocessable();

    expect([$this->room->fresh()->getRawOriginal(), Reservation::orderBy('id')->get()->map->getRawOriginal()->all(), AuditLog::count()])->toBe($before);
})->with([[true, 'available'], [true, 'maintenance'], [true, 'unavailable'], [false, 'occupied']]);

it('CP04 preserves administrator price edits that do not change occupancy', function () {
    $actor = User::factory()->create(['role' => UserRole::ADMIN, 'hotel_id' => $this->hotel->id]);
    $this->room->update(['status' => RoomStatus::OCCUPIED]);
    $guest = Reservation::factory()->create(['room_id' => $this->room->id, 'status' => 'checked_in']);
    $before = $guest->fresh()->getRawOriginal();

    $this->withToken($actor->createToken('admin-price')->plainTextToken)
        ->putJson("/api/admin/rooms/{$this->room->id}", ['price' => 150])->assertOk();

    expect($this->room->fresh()->price)->toBe('150.00')
        ->and($this->room->fresh()->status)->toBe(RoomStatus::OCCUPIED)
        ->and($guest->fresh()->getRawOriginal())->toBe($before);
});
