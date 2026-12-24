<?php

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionStatus;
use App\Models\Payment;
use App\Models\Reservation;

it('calculates reservation payment status using only paid and completed transactions', function (array $transactions, PaymentStatus $expected) {
    $reservation = Reservation::factory()->create(['total_amount' => '100.00', 'payment_status' => PaymentStatus::PENDING]);
    foreach ($transactions as $index => [$amount, $status]) {
        Payment::create(['reservation_id' => $reservation->id, 'amount' => $amount, 'currency' => 'ETB',
            'method' => PaymentMethod::CHAPA, 'status' => $status, 'transaction_reference' => "test-$index"]);
    }
    expect($reservation->calculatePaymentStatus())->toBe($expected)
        ->and($reservation->fresh()->payment_status)->toBe($expected);
})->with([
    'no payments' => [[], PaymentStatus::PENDING],
    'partial' => [[[50, PaymentTransactionStatus::PAID]], PaymentStatus::PENDING],
    'exact' => [[[100, PaymentTransactionStatus::COMPLETED]], PaymentStatus::PAID],
    'split' => [[[33.33, PaymentTransactionStatus::PAID], [66.67, PaymentTransactionStatus::COMPLETED]], PaymentStatus::PAID],
    'ignore pending and failed' => [[[20, PaymentTransactionStatus::PAID], [80, PaymentTransactionStatus::PENDING], [100, PaymentTransactionStatus::FAILED]], PaymentStatus::PENDING],
    'ignore refunded' => [[[100, PaymentTransactionStatus::REFUNDED]], PaymentStatus::PENDING],
]);
