<?php

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionStatus;
use App\Models\Payment;
use App\Models\Reservation;

function cp03AggregatePayment(Reservation $reservation, string $amount, string $currency, PaymentTransactionStatus $status, string $ref): Payment
{
    return Payment::create([
        'reservation_id' => $reservation->id, 'amount' => $amount, 'currency' => $currency,
        'method' => PaymentMethod::CHAPA, 'status' => $status,
        'transaction_reference' => $ref, 'paid_at' => now()->subHour(),
    ]);
}

it('T21 never adds foreign-currency captures to an ETB reservation total', function (array $payments) {
    // V1 reservation quotes are ETB; the reservation schema has no currency.
    $reservation = Reservation::factory()->create(['total_amount' => '100.00', 'payment_status' => PaymentStatus::PENDING]);
    foreach ($payments as $index => [$amount, $currency]) {
        cp03AggregatePayment($reservation, $amount, $currency, PaymentTransactionStatus::PAID, 'aggregate-'.$index);
    }
    $before = Payment::orderBy('id')->get()->map->getRawOriginal()->all();

    expect($reservation->calculatePaymentStatus())->toBe(PaymentStatus::PENDING)
        ->and($reservation->fresh()->payment_status)->toBe(PaymentStatus::PENDING)
        ->and(Payment::orderBy('id')->get()->map->getRawOriginal()->all())->toBe($before);
})->with([
    'foreign currency only' => [[['100.00', 'USD']]],
    'one minor unit short' => [[['99.99', 'ETB'], ['0.01', 'USD']]],
    'mixed currency' => [[['50.00', 'ETB'], ['50.00', 'USD']]],
]);

it('T21 preserves a fully refunded reservation on recalculation when no captured funds remain', function () {
    $reservation = Reservation::factory()->create(['total_amount' => '100.00', 'payment_status' => PaymentStatus::REFUNDED]);
    cp03AggregatePayment($reservation, '100.00', 'ETB', PaymentTransactionStatus::REFUNDED, 'aggregate-refunded');
    $before = Payment::sole()->getRawOriginal();

    expect($reservation->calculatePaymentStatus())->toBe(PaymentStatus::REFUNDED)
        ->and($reservation->fresh()->payment_status)->toBe(PaymentStatus::REFUNDED)
        ->and(Payment::sole()->getRawOriginal())->toBe($before);
});

it('T21 excludes foreign captures even when recalculating an already refunded ETB reservation', function () {
    $reservation = Reservation::factory()->create(['total_amount' => '100.00', 'payment_status' => PaymentStatus::REFUNDED]);
    cp03AggregatePayment($reservation, '100.00', 'ETB', PaymentTransactionStatus::REFUNDED, 'aggregate-etb-refunded');
    cp03AggregatePayment($reservation, '100.00', 'USD', PaymentTransactionStatus::PAID, 'aggregate-usd-captured');

    expect($reservation->calculatePaymentStatus())->toBe(PaymentStatus::REFUNDED)
        ->and($reservation->fresh()->payment_status)->toBe(PaymentStatus::REFUNDED);
});
