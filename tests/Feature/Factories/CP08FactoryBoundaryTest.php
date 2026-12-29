<?php

use App\Enums\RoomStatus;
use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;

it('CP08 global user states clear previous tenant and supervisor assignments', function (string $state, UserRole $role) {
    $hotel = Hotel::factory()->create();
    $supervisor = User::factory()->manager($hotel)->create();

    $user = User::factory()
        ->receptionist($hotel)
        ->state(['supervisor_id' => $supervisor->id])
        ->{$state}()
        ->create();

    expect($user->role)->toBe($role)
        ->and($user->hotel_id)->toBeNull()
        ->and($user->supervisor_id)->toBeNull();
})->with([
    ['client', UserRole::CLIENT],
    ['superadmin', UserRole::SUPERADMIN],
]);

it('CP08 named tenant states reject an unsaved hotel', function () {
    expect(fn () => User::factory()->manager(Hotel::factory()->make())->create())
        ->toThrow(InvalidArgumentException::class);

    expect(User::count())->toBe(0)
        ->and(Hotel::count())->toBe(0);
});

it('CP08 explicit local identity rejects malformed phone input', function () {
    expect(fn () => User::factory()->localIdentity('0900002001')->create())
        ->toThrow(InvalidArgumentException::class);

    expect(User::count())->toBe(0);
});

it('CP08 quoted fixtures reject unsaved room or client models', function (bool $unsavedRoom) {
    $roomFactory = Room::factory()->available()->state(['capacity' => 2, 'price' => '100.00']);
    $room = $unsavedRoom ? $roomFactory->make() : $roomFactory->create();
    $client = $unsavedRoom ? User::factory()->client()->create() : User::factory()->client()->make();

    expect(fn () => Reservation::factory()->quoted($room, $client, '2027-01-12', '2027-01-15', 1)->create())
        ->toThrow(InvalidArgumentException::class);

    expect(Reservation::count())->toBe(0);
})->with([true, false]);

it('CP08 quoted fixtures consult persisted room state rather than stale model attributes', function () {
    $room = Room::factory()->available()->create(['capacity' => 2, 'price' => '100.00']);
    $client = User::factory()->client()->create();
    Room::query()->whereKey($room->id)->update(['status' => RoomStatus::MAINTENANCE->value]);

    expect($room->status)->toBe(RoomStatus::AVAILABLE);
    expect(fn () => Reservation::factory()->quoted($room, $client, '2027-01-12', '2027-01-15', 1)->create())
        ->toThrow(InvalidArgumentException::class);

    expect(Reservation::count())->toBe(0);
});

it('CP08 quoted fixtures reject a privileged account as client', function () {
    $room = Room::factory()->available()->create(['capacity' => 2, 'price' => '100.00']);
    $admin = User::factory()->superadmin()->create();

    expect(fn () => Reservation::factory()->quoted($room, $admin, '2027-01-12', '2027-01-15', 1)->create())
        ->toThrow(InvalidArgumentException::class);

    expect(Reservation::count())->toBe(0);
});

it('CP08 quoted fixtures reject totals exceeding the supported decimal range', function () {
    $room = Room::factory()->available()->create(['capacity' => 2, 'price' => '9999.99']);
    $client = User::factory()->client()->create();

    expect(fn () => Reservation::factory()->quoted($room, $client, '2027-01-12', '2077-01-12', 1)->create())
        ->toThrow(InvalidArgumentException::class);

    expect(Reservation::count())->toBe(0);
});
