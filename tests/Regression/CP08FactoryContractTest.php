<?php

use App\Enums\PaymentStatus;
use App\Enums\RoomStatus;
use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

it('CP08 factory creates explicit global and tenant scoped user roles', function (string $state, UserRole $role, bool $tenantScoped) {
    $hotel = Hotel::factory()->create();
    $factory = User::factory();
    $user = ($tenantScoped ? $factory->{$state}($hotel) : $factory->{$state}())->create();

    expect($user->role)->toBe($role)
        ->and($user->hotel_id)->toBe($tenantScoped ? $hotel->id : null)
        ->and($user->active)->toBeTrue()
        ->and($user->email_verified_at)->not->toBeNull();
})->with([
    ['client', UserRole::CLIENT, false],
    ['superadmin', UserRole::SUPERADMIN, false],
    ['admin', UserRole::ADMIN, true],
    ['manager', UserRole::MANAGER, true],
    ['receptionist', UserRole::RECEPTIONIST, true],
]);

it('CP08 factory provides an explicit local password identity and independent inactive state', function () {
    $user = User::factory()->client()->localIdentity('+251900002001')->inactive()->unverified()->create();

    expect($user->phone_number)->toBe('+251900002001')
        ->and($user->active)->toBeFalse()
        ->and($user->email_verified_at)->toBeNull()
        ->and(Hash::check('password', $user->password))->toBeTrue()
        ->and($user->hotel_id)->toBeNull();
});

it('CP08 factory produces explicit room status in the supplied hotel', function (string $state, RoomStatus $status) {
    $hotel = Hotel::factory()->create();
    $room = Room::factory()->for($hotel)->{$state}()->create();

    expect($room->hotel_id)->toBe($hotel->id)
        ->and($room->status)->toBe($status);
})->with([
    ['available', RoomStatus::AVAILABLE],
    ['unavailable', RoomStatus::UNAVAILABLE],
    ['maintenance', RoomStatus::MAINTENANCE],
]);

it('CP08 factory constructs coherent quoted reservations without manufacturing payment evidence', function (string $status) {
    $this->travelTo(now()->setDate(2026, 1, 10)->startOfDay());
    $room = Room::factory()->create(['status' => RoomStatus::AVAILABLE, 'price' => '123.45', 'capacity' => 2]);
    $client = User::factory()->create(['role' => UserRole::CLIENT, 'hotel_id' => null]);

    $reservation = Reservation::factory()
        ->quoted($room, $client, '2026-01-12', '2026-01-15', 2, $status)
        ->create();

    expect($reservation->room_id)->toBe($room->id)
        ->and($reservation->user_id)->toBe($client->id)
        ->and($reservation->check_in->toDateString())->toBe('2026-01-12')
        ->and($reservation->check_out->toDateString())->toBe('2026-01-15')
        ->and($reservation->guests)->toBe(2)
        ->and($reservation->status)->toBe($status)
        ->and($reservation->total_amount)->toBe('370.35')
        ->and($reservation->payment_status)->toBe(PaymentStatus::PENDING)
        ->and($reservation->payments()->count())->toBe(0)
        ->and($reservation->capturedMinorUnits())->toBe(0);
})->with(['pending', 'confirmed']);

it('CP08 factory rejects invalid quote inputs before inserting a reservation', function (string $arrival, string $departure, int $guests, string $status, RoomStatus $roomStatus) {
    $this->travelTo(now()->setDate(2026, 1, 10)->startOfDay());
    $room = Room::factory()->create(['status' => $roomStatus, 'price' => '123.45', 'capacity' => 2]);
    $client = User::factory()->create(['role' => UserRole::CLIENT]);

    expect(fn () => Reservation::factory()->quoted($room, $client, $arrival, $departure, $guests, $status)->create())
        ->toThrow(InvalidArgumentException::class);

    expect(Reservation::count())->toBe(0);
})->with([
    ['2026-01-12', '2026-01-12', 2, 'pending', RoomStatus::AVAILABLE],
    ['2026-02-30', '2026-03-02', 2, 'pending', RoomStatus::AVAILABLE],
    ['2026-01-12', '2026-01-15', 3, 'pending', RoomStatus::AVAILABLE],
    ['2026-01-12', '2026-01-15', 0, 'pending', RoomStatus::AVAILABLE],
    ['2026-01-12', '2026-01-15', 2, 'checked_out', RoomStatus::AVAILABLE],
    ['2026-01-12', '2026-01-15', 2, 'confirmed', RoomStatus::MAINTENANCE],
]);

it('CP08 factory keeps intentionally invalid explicit overrides available for negative tests', function () {
    $room = Room::factory()->create(['status' => RoomStatus::AVAILABLE, 'price' => '100.00', 'capacity' => 2]);
    $client = User::factory()->create(['role' => UserRole::CLIENT]);

    $reservation = Reservation::factory()
        ->quoted($room, $client, '2027-01-12', '2027-01-15', 2, 'pending')
        ->create(['guests' => 9]);

    expect($reservation->guests)->toBe(9);
});
