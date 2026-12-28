<?php

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionStatus;
use App\Models\Payment;
use App\Models\Reservation;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config(['services.chapa.base_url' => 'https://gateway.example.test/v1', 'services.chapa.secret_key' => 'fake-verify-key']);
    Http::preventStrayRequests();
});

it('T02 does not mark an amount or currency mismatch as a completed payment', function (array $data) {
    $reservation = Reservation::factory()->create(['total_amount' => 200, 'payment_status' => PaymentStatus::PENDING]);
    $payment = Payment::create(['reservation_id' => $reservation->id, 'amount' => 200, 'currency' => 'ETB',
        'method' => PaymentMethod::CHAPA, 'status' => PaymentTransactionStatus::INITIATED, 'transaction_reference' => 'verify-mismatch']);
    Http::fake(['https://gateway.example.test/v1/transaction/verify/verify-mismatch' => Http::response(['data' => $data + ['status' => 'success', 'tx_ref' => 'verify-mismatch']])]);
    $this->getJson('/api/payments/chapa/verify?tx_ref=verify-mismatch');
    Http::assertSentCount(1);
    expect($payment->fresh()->status)->not->toBeIn([PaymentTransactionStatus::PAID, PaymentTransactionStatus::COMPLETED])
        ->and($reservation->fresh()->payment_status)->not->toBe(PaymentStatus::PAID)
        ->and($payment->fresh()->paid_at)->toBeNull();
})->with([[['amount' => 1, 'currency' => 'ETB']], [['amount' => 200, 'currency' => 'USD']]]);

it('T02 preserves a refunded payment when a stale verification returns success', function () {
    $reservation = Reservation::factory()->create(['total_amount' => 200, 'payment_status' => PaymentStatus::REFUNDED]);
    $payment = Payment::create(['reservation_id' => $reservation->id, 'amount' => 200, 'currency' => 'ETB',
        'method' => PaymentMethod::CHAPA, 'status' => PaymentTransactionStatus::REFUNDED, 'transaction_reference' => 'verify-refunded',
        'paid_at' => now()->subHours(2)]);
    $original = $payment->fresh()->paid_at;
    Http::fake(['https://gateway.example.test/v1/transaction/verify/verify-refunded' => Http::response(['data' => ['amount' => 200, 'currency' => 'ETB', 'status' => 'success', 'tx_ref' => 'verify-refunded']])]);
    $this->getJson('/api/payments/chapa/verify?tx_ref=verify-refunded');
    expect($payment->fresh()->status)->toBe(PaymentTransactionStatus::REFUNDED)
        ->and($reservation->fresh()->payment_status)->toBe(PaymentStatus::REFUNDED)
        ->and($payment->fresh()->paid_at->eq($original))->toBeTrue();
});
