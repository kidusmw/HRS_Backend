<?php

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionStatus;
use App\Models\Payment;
use App\Models\Reservation;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 1, 10)->startOfDay());
    config([
        'services.chapa.base_url' => 'https://gateway.example.test/v1',
        'services.chapa.secret_key' => 'fake-cp03-verify-key',
    ]);
    Http::preventStrayRequests();

    $this->reservation = Reservation::factory()->create([
        'total_amount' => 200,
        'payment_status' => PaymentStatus::PENDING,
    ]);
    $this->payment = Payment::create([
        'reservation_id' => $this->reservation->id,
        'amount' => 200,
        'currency' => 'ETB',
        'method' => PaymentMethod::CHAPA,
        'status' => PaymentTransactionStatus::INITIATED,
        'transaction_reference' => 'cp03-verify',
        'meta' => ['original' => 'preserve'],
    ]);
});

it('T02 preserves captured settlement when a later verification reports pending or failed', function (string $status) {
    $this->payment->update([
        'status' => PaymentTransactionStatus::COMPLETED,
        'paid_at' => now()->subHour(),
    ]);
    $this->reservation->update(['payment_status' => PaymentStatus::PAID]);
    $paidAt = $this->payment->fresh()->paid_at;

    Http::fake(['https://gateway.example.test/v1/transaction/verify/cp03-verify' => Http::response([
        'status' => 'success',
        'data' => ['tx_ref' => 'cp03-verify', 'status' => $status, 'amount' => '200.00', 'currency' => 'ETB'],
    ])]);

    $response = $this->getJson('/api/payments/chapa/verify?tx_ref=cp03-verify');
    Http::assertSentCount(1);

    $payment = $this->payment->fresh();
    expect($response->status())->toBeLessThan(500)
        ->and($payment->status)->toBe(PaymentTransactionStatus::COMPLETED)
        ->and($payment->paid_at->eq($paidAt))->toBeTrue()
        ->and($payment->meta['original'])->toBe('preserve')
        ->and($this->reservation->fresh()->payment_status)->toBe(PaymentStatus::PAID);
    $this->assertDatabaseCount('reservations', 1);
    $this->assertDatabaseCount('payments', 1);
})->with(['pending', 'failed']);

it('T20 rejects successful verification referring to a different transaction or one minor unit less', function (string $reference, string $amount) {
    Http::fake(['https://gateway.example.test/v1/transaction/verify/cp03-verify' => Http::response([
        'status' => 'success',
        'data' => ['tx_ref' => $reference, 'status' => 'success', 'amount' => $amount, 'currency' => 'ETB'],
    ])]);

    $response = $this->getJson('/api/payments/chapa/verify?tx_ref=cp03-verify');
    Http::assertSentCount(1);

    $payment = $this->payment->fresh();
    expect($response->status())->toBeLessThan(500)
        ->and($payment->status)->not->toBeIn([PaymentTransactionStatus::PAID, PaymentTransactionStatus::COMPLETED])
        ->and($payment->paid_at)->toBeNull()
        ->and($payment->meta['original'])->toBe('preserve')
        ->and($this->reservation->fresh()->payment_status)->toBe(PaymentStatus::PENDING);
    $this->assertDatabaseCount('payments', 1);
})->with([
    'different transaction' => ['another-reference', '200.00'],
    'one minor unit less' => ['cp03-verify', '199.99'],
]);
