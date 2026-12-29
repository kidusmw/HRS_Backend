<?php

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionStatus;
use App\Models\Hotel;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\ReservationIntent;
use App\Models\Room;
use App\Models\User;

function cp08FinancialFactoryFixture(): array
{
    $hotel = Hotel::factory()->create();
    $room = Room::factory()->for($hotel)->available()->create([
        'type' => 'Standard',
        'capacity' => 2,
        'price' => '123.45',
    ]);
    $client = User::factory()->client()->create();

    return [$hotel, $room, $client];
}

it('CP08 intent factory creates a coherent quote without allocating inventory or fabricating payments', function () {
    $this->travelTo(now()->setDate(2027, 1, 10)->startOfDay());
    [$hotel, $room, $client] = cp08FinancialFactoryFixture();

    $intent = ReservationIntent::factory()->quoted($room, $client, '2027-01-12', '2027-01-15')->create();

    expect($intent->hotel_id)->toBe($hotel->id)
        ->and($intent->user_id)->toBe($client->id)
        ->and($intent->room_type)->toBe('Standard')
        ->and($intent->check_in->toDateString())->toBe('2027-01-12')
        ->and($intent->check_out->toDateString())->toBe('2027-01-15')
        ->and($intent->nights)->toBe(3)
        ->and($intent->total_amount)->toBe('370.35')
        ->and($intent->currency)->toBe('ETB')
        ->and($intent->status)->toBe('pending')
        ->and($intent->expires_at->equalTo(now()->addHours(24)))->toBeTrue()
        ->and($intent->payments()->count())->toBe(0)
        ->and(Reservation::count())->toBe(0);
});

it('CP08 intent factory supports an explicit expired state with a past deadline', function () {
    $this->travelTo(now()->setDate(2027, 1, 10)->startOfDay());
    [, $room, $client] = cp08FinancialFactoryFixture();

    $intent = ReservationIntent::factory()->quoted($room, $client, '2027-01-12', '2027-01-15')->expired()->create();

    expect($intent->status)->toBe('expired')
        ->and($intent->expires_at->lessThan(now()))->toBeTrue()
        ->and($intent->payments()->count())->toBe(0);
});

it('CP08 intent factory rejects malformed dates or nonpositive stay', function (string $arrival, string $departure) {
    $this->travelTo(now()->setDate(2027, 1, 10)->startOfDay());
    [, $room, $client] = cp08FinancialFactoryFixture();

    expect(fn () => ReservationIntent::factory()->quoted($room, $client, $arrival, $departure)->create())
        ->toThrow(InvalidArgumentException::class);

    expect(ReservationIntent::count())->toBe(0);
})->with([
    ['2027-02-30', '2027-03-03'],
    ['2027-01-12', '2027-01-12'],
    ['2027-01-09', '2027-01-12'],
]);

it('CP08 payment factory creates only synthetic initiated intent evidence with a unique reference', function () {
    $this->travelTo(now()->setDate(2027, 1, 10)->startOfDay());
    [, $room, $client] = cp08FinancialFactoryFixture();
    $first = ReservationIntent::factory()->quoted($room, $client, '2027-01-12', '2027-01-15')->create();
    $second = ReservationIntent::factory()->quoted($room, $client, '2027-01-15', '2027-01-18')->create();

    $payment = Payment::factory()->initiatedForIntent($first)->create();
    $other = Payment::factory()->initiatedForIntent($second)->create();

    expect($payment->reservation_intent_id)->toBe($first->id)
        ->and($payment->reservation_id)->toBeNull()
        ->and($payment->amount)->toBe('370.35')
        ->and($payment->currency)->toBe('ETB')
        ->and($payment->method)->toBe(PaymentMethod::CHAPA)
        ->and($payment->status)->toBe(PaymentTransactionStatus::INITIATED)
        ->and($payment->paid_at)->toBeNull()
        ->and($payment->collected_by)->toBeNull()
        ->and($payment->transaction_reference)->toStartWith('fixture-')
        ->and($payment->transaction_reference)->not->toBe($other->transaction_reference)
        ->and($payment->meta['fixture'] ?? false)->toBeTrue()
        ->and($payment->meta)->not->toHaveKey('chapa_verification')
        ->and($payment->meta)->not->toHaveKey('chapa_init_response')
        ->and($first->fresh()->status)->toBe('pending')
        ->and(Reservation::count())->toBe(0);
});

it('CP08 payment factory rejects expired and deadline-less checkout intents', function (string $state) {
    $this->travelTo(now()->setDate(2027, 1, 10)->startOfDay());
    [, $room, $client] = cp08FinancialFactoryFixture();
    $factory = ReservationIntent::factory()->quoted($room, $client, '2027-01-12', '2027-01-15');
    $intent = $state === 'expired' ? $factory->expired()->create() : $factory->create(['expires_at' => null]);

    expect(fn () => Payment::factory()->initiatedForIntent($intent)->create())
        ->toThrow(InvalidArgumentException::class);

    expect(Payment::count())->toBe(0);
})->with(['expired', 'missing deadline']);

it('CP08 collected cash fixtures support exact aggregate payment reconciliation', function (string $amount, PaymentStatus $expected) {
    [$hotel, $room, $client] = cp08FinancialFactoryFixture();
    $reservation = Reservation::factory()->quoted($room, $client, '2027-01-12', '2027-01-15', 1)->create();
    $collector = User::factory()->receptionist($hotel)->create();

    $payment = Payment::factory()->collectedForReservation($reservation, $collector, $amount)->create();

    expect($payment->reservation_id)->toBe($reservation->id)
        ->and($payment->reservation_intent_id)->toBeNull()
        ->and($payment->collected_by)->toBe($collector->id)
        ->and($payment->amount)->toBe($amount)
        ->and($payment->currency)->toBe('ETB')
        ->and($payment->method)->toBe(PaymentMethod::CASH)
        ->and($payment->status)->toBe(PaymentTransactionStatus::PAID)
        ->and($payment->paid_at)->not->toBeNull()
        ->and($payment->meta['fixture'] ?? false)->toBeTrue()
        ->and($reservation->fresh()->payment_status)->toBe(PaymentStatus::PENDING)
        ->and($reservation->calculatePaymentStatus())->toBe($expected)
        ->and($reservation->fresh()->payment_status)->toBe($expected);
})->with([
    ['100.00', PaymentStatus::PENDING],
    ['370.35', PaymentStatus::PAID],
]);

it('CP08 collected cash fixtures reject cross-tenant collectors or invalid amounts', function (bool $crossTenant, string $amount) {
    [$hotel, $room, $client] = cp08FinancialFactoryFixture();
    $reservation = Reservation::factory()->quoted($room, $client, '2027-01-12', '2027-01-15', 1)->create();
    $collector = User::factory()->receptionist($crossTenant ? Hotel::factory()->create() : $hotel)->create();

    expect(fn () => Payment::factory()->collectedForReservation($reservation, $collector, $amount)->create())
        ->toThrow(InvalidArgumentException::class);

    expect(Payment::count())->toBe(0)
        ->and($reservation->fresh()->payment_status)->toBe(PaymentStatus::PENDING);
})->with([
    [true, '100.00'],
    [false, '0.00'],
    [false, '100.001'],
    [false, '370.36'],
]);
