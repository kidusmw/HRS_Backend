<?php

use App\Enums\PaymentStatus;
use App\Models\Hotel;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\ReservationIntent;
use App\Models\Room;
use App\Models\User;

function cp08FinancialBoundaryFixture(): array
{
    $hotel = Hotel::factory()->create();
    $room = Room::factory()->for($hotel)->available()->create([
        'type' => 'Standard',
        'price' => '123.45',
        'capacity' => 2,
    ]);
    $client = User::factory()->client()->create();

    return [$hotel, $room, $client];
}

it('CP08 payment factory refuses ownerless records even with an explicit amount', function () {
    expect(fn () => Payment::factory()->create(['amount' => '1.00']))
        ->toThrow(InvalidArgumentException::class);

    expect(Payment::count())->toBe(0)
        ->and(Reservation::count())->toBe(0)
        ->and(ReservationIntent::count())->toBe(0);
});

it('CP08 initiated fixture rejects a second checkout for the same persisted intent', function () {
    $this->travelTo(now()->setDate(2027, 1, 10)->startOfDay());
    [, $room, $client] = cp08FinancialBoundaryFixture();
    $intent = ReservationIntent::factory()->quoted($room, $client, '2027-01-12', '2027-01-15')->create();
    $first = Payment::factory()->initiatedForIntent($intent)->create();
    $snapshot = $first->fresh()->getRawOriginal();

    expect(fn () => Payment::factory()->initiatedForIntent($intent)->create())
        ->toThrow(InvalidArgumentException::class);

    expect(Payment::count())->toBe(1)
        ->and($first->fresh()->getRawOriginal())->toBe($snapshot)
        ->and($intent->fresh()->status)->toBe('pending');
});

it('CP08 initiated fixture rejects an intent at the exact deadline or with inconsistent currency', function (string $case) {
    $this->travelTo(now()->setDate(2027, 1, 10)->startOfDay());
    [, $room, $client] = cp08FinancialBoundaryFixture();
    $attributes = $case === 'deadline' ? ['expires_at' => now()] : ['currency' => 'USD'];
    $intent = ReservationIntent::factory()->quoted($room, $client, '2027-01-12', '2027-01-15')->create($attributes);

    expect(fn () => Payment::factory()->initiatedForIntent($intent)->create())
        ->toThrow(InvalidArgumentException::class);

    expect(Payment::count())->toBe(0);
})->with(['deadline', 'currency']);

it('CP08 initiated fixture consults persisted intent status instead of stale model attributes', function () {
    $this->travelTo(now()->setDate(2027, 1, 10)->startOfDay());
    [, $room, $client] = cp08FinancialBoundaryFixture();
    $intent = ReservationIntent::factory()->quoted($room, $client, '2027-01-12', '2027-01-15')->create();
    ReservationIntent::query()->whereKey($intent->id)->update(['status' => 'expired']);

    expect($intent->status)->toBe('pending');
    expect(fn () => Payment::factory()->initiatedForIntent($intent)->create())
        ->toThrow(InvalidArgumentException::class);

    expect(Payment::count())->toBe(0);
});

it('CP08 quoted intent fixtures reject a privileged client or unavailable room', function (string $case) {
    $this->travelTo(now()->setDate(2027, 1, 10)->startOfDay());
    [, $room, $client] = cp08FinancialBoundaryFixture();

    if ($case === 'client') {
        $client = User::factory()->superadmin()->create();
    } else {
        $room->update(['status' => 'maintenance']);
    }

    expect(fn () => ReservationIntent::factory()->quoted($room, $client, '2027-01-12', '2027-01-15')->create())
        ->toThrow(InvalidArgumentException::class);

    expect(ReservationIntent::count())->toBe(0)
        ->and(Reservation::count())->toBe(0)
        ->and(Payment::count())->toBe(0);
})->with(['client', 'room']);

it('CP08 collected fixture refuses inactive or non-receptionist collectors', function (string $case) {
    [$hotel, $room, $client] = cp08FinancialBoundaryFixture();
    $reservation = Reservation::factory()->quoted($room, $client, '2027-01-12', '2027-01-15', 1)->create();
    $collector = $case === 'inactive'
        ? User::factory()->receptionist($hotel)->inactive()->create()
        : User::factory()->manager($hotel)->create();

    expect(fn () => Payment::factory()->collectedForReservation($reservation, $collector, '100.00')->create())
        ->toThrow(InvalidArgumentException::class);

    expect(Payment::count())->toBe(0)
        ->and($reservation->fresh()->payment_status)->toBe(PaymentStatus::PENDING);
})->with(['inactive', 'manager']);

it('CP08 sequential cash fixtures preserve previous evidence and enforce the remaining quote', function () {
    [$hotel, $room, $client] = cp08FinancialBoundaryFixture();
    $reservation = Reservation::factory()->quoted($room, $client, '2027-01-12', '2027-01-15', 1)->create();
    $collector = User::factory()->receptionist($hotel)->create();
    $first = Payment::factory()->collectedForReservation($reservation, $collector, '100.00')->create();
    $snapshot = $first->fresh()->getRawOriginal();

    expect(fn () => Payment::factory()->collectedForReservation($reservation, $collector, '270.36')->create())
        ->toThrow(InvalidArgumentException::class);

    expect(Payment::count())->toBe(1)
        ->and($first->fresh()->getRawOriginal())->toBe($snapshot);

    $second = Payment::factory()->collectedForReservation($reservation, $collector, '270.35')->create();

    expect($second->amount)->toBe('270.35')
        ->and($reservation->capturedMinorUnits())->toBe(37035)
        ->and($reservation->fresh()->payment_status)->toBe(PaymentStatus::PENDING)
        ->and($reservation->calculatePaymentStatus())->toBe(PaymentStatus::PAID)
        ->and($first->fresh()->getRawOriginal())->toBe($snapshot)
        ->and(Payment::count())->toBe(2);
});
