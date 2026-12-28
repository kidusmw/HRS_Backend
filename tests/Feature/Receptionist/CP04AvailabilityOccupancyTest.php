<?php

use App\Enums\RoomStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 1, 10)->startOfDay());
    $this->hotel = Hotel::factory()->create();
    $this->room = Room::factory()->create([
        'hotel_id' => $this->hotel->id, 'type' => 'Standard',
        'price' => '100.00', 'status' => RoomStatus::AVAILABLE,
    ]);
    $this->actor = User::factory()->create(['hotel_id' => $this->hotel->id, 'role' => UserRole::RECEPTIONIST]);
});

it('CP04 rejects zero-night availability requests consistently with booking validation', function (string $surface) {
    $this->actingAs($this->actor, 'sanctum');
    $url = $surface === 'customer'
        ? "/api/customer/hotels/{$this->hotel->id}/availability?start=2026-01-10&end=2026-01-10"
        : '/api/receptionist/rooms/available?check_in=2026-01-10&check_out=2026-01-10';

    $this->getJson($url)->assertBadRequest();
})->with(['customer', 'receptionist']);

it('CP04 honors the existing inclusive overlap rule at the last requested calendar date', function () {
    Reservation::factory()->create([
        'room_id' => $this->room->id, 'status' => 'confirmed',
        'check_in' => '2026-01-12', 'check_out' => '2026-01-14',
    ]);

    $this->getJson("/api/customer/hotels/{$this->hotel->id}/availability?start=2026-01-10&end=2026-01-12")
        ->assertOk()->assertJsonPath('data.0.availableRooms', 0)->assertJsonPath('data.0.priceFrom', null);
    $this->actingAs($this->actor, 'sanctum')
        ->getJson('/api/receptionist/rooms/available?check_in=2026-01-10&check_out=2026-01-12')
        ->assertOk()->assertJsonCount(0, 'data');
});

it('CP04 keeps physical occupancy separate from a future reservation on checkout', function () {
    $this->room->update(['status' => RoomStatus::OCCUPIED]);
    $departure = Reservation::factory()->create([
        'room_id' => $this->room->id, 'status' => 'checked_in',
        'check_in' => '2026-01-08', 'check_out' => '2026-01-10',
    ]);
    $future = Reservation::factory()->create([
        'room_id' => $this->room->id, 'status' => 'confirmed',
        'check_in' => '2026-01-12', 'check_out' => '2026-01-14',
    ]);
    $before = $future->fresh()->getRawOriginal();
    $this->actingAs($this->actor, 'sanctum')
        ->patchJson("/api/receptionist/reservations/{$departure->id}/check-out")->assertOk();

    expect($departure->fresh()->status)->toBe('checked_out')
        ->and($this->room->fresh()->status)->toBe(RoomStatus::MAINTENANCE)
        ->and($future->fresh()->getRawOriginal())->toBe($before);
});

it('CP04 rejects marking a room occupied based only on a future confirmed booking', function () {
    Reservation::factory()->create([
        'room_id' => $this->room->id, 'status' => 'confirmed',
        'check_in' => '2026-01-12', 'check_out' => '2026-01-14',
    ]);
    $before = [$this->room->fresh()->getRawOriginal(), AuditLog::count()];
    $this->actingAs($this->actor, 'sanctum')
        ->patchJson("/api/receptionist/rooms/{$this->room->id}/status", ['status' => 'occupied'])
        ->assertUnprocessable();
    expect([$this->room->fresh()->getRawOriginal(), AuditLog::count()])->toBe($before);
});

it('CP04 rejects manually clearing physical occupancy while a guest remains checked in', function (string $status) {
    $this->room->update(['status' => RoomStatus::OCCUPIED]);
    $guest = Reservation::factory()->create([
        'room_id' => $this->room->id, 'status' => 'checked_in',
        'check_in' => '2026-01-07', 'check_out' => '2026-01-09',
    ]);
    $before = [$this->room->fresh()->getRawOriginal(), $guest->fresh()->getRawOriginal(), AuditLog::count()];
    $this->actingAs($this->actor, 'sanctum')
        ->patchJson("/api/receptionist/rooms/{$this->room->id}/status", ['status' => $status])
        ->assertUnprocessable();
    expect([$this->room->fresh()->getRawOriginal(), $guest->fresh()->getRawOriginal(), AuditLog::count()])->toBe($before);
})->with(['available', 'maintenance', 'unavailable']);

it('CP04 rolls back manual room status change when its required audit cannot be saved', function () {
    $before = [$this->room->fresh()->getRawOriginal(), AuditLog::count()];
    $attempted = false;
    AuditLog::creating(function (AuditLog $log) use (&$attempted) {
        if ($log->action === 'room.status.updated') {
            $attempted = true;
            throw new RuntimeException('Synthetic room audit failure');
        }
    });
    $this->actingAs($this->actor, 'sanctum')
        ->patchJson("/api/receptionist/rooms/{$this->room->id}/status", ['status' => 'maintenance'])
        ->assertServerError();
    expect($attempted)->toBeTrue()
        ->and([$this->room->fresh()->getRawOriginal(), AuditLog::count()])->toBe($before);
});

it('CP04 permits a room with a checked-in guest to retain occupied status after the scheduled checkout', function () {
    $this->room->update(['status' => RoomStatus::OCCUPIED]);
    Reservation::factory()->create([
        'room_id' => $this->room->id, 'status' => 'checked_in',
        'check_in' => '2026-01-07', 'check_out' => '2026-01-09',
    ]);
    $this->actingAs($this->actor, 'sanctum')
        ->patchJson("/api/receptionist/rooms/{$this->room->id}/status", ['status' => 'occupied'])
        ->assertOk();
    expect($this->room->fresh()->status)->toBe(RoomStatus::OCCUPIED);
});
