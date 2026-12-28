<?php

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionStatus;
use App\Models\Payment;
use App\Models\Reservation;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 1, 10)->startOfDay());
    config(['services.chapa.base_url' => 'https://gateway.example.test/v1', 'services.chapa.secret_key' => 'fake-verify-key']);
    Http::preventStrayRequests();
    $this->reservation = Reservation::factory()->create(['total_amount' => 200, 'payment_status' => PaymentStatus::PENDING]);
    $this->payment = Payment::create(['reservation_id' => $this->reservation->id, 'amount' => 200, 'currency' => 'ETB',
        'method' => PaymentMethod::CHAPA, 'status' => PaymentTransactionStatus::INITIATED,
        'transaction_reference' => 'verify-baseline', 'meta' => ['original' => 'preserved']]);
});

it('verifies a linked payment and preserves its original correlation data', function (string $providerStatus, PaymentTransactionStatus $expected) {
    $body = ['data' => ['tx_ref' => 'verify-baseline', 'status' => $providerStatus, 'amount' => 200, 'currency' => 'ETB']];
    Http::fake(['https://gateway.example.test/v1/transaction/verify/verify-baseline' => Http::response($body)]);
    $this->getJson('/api/payments/chapa/verify?tx_ref=verify-baseline')->assertOk()
        ->assertJsonPath('data.tx_ref', 'verify-baseline')->assertJsonPath('data.status', $providerStatus);
    $payment = $this->payment->fresh();
    // JSON objects are unordered; normalize only the known object levels.
    $stored = $payment->meta['chapa_verification'];
    ksort($stored['data']);
    ksort($body['data']);
    ksort($stored);
    ksort($body);
    expect($payment->status)->toBe($expected)
        ->and($payment->meta['original'])->toBe('preserved')
        ->and($stored)->toBe($body)
        ->and($payment->reservation_id)->toBe($this->reservation->id);
    if ($expected === PaymentTransactionStatus::COMPLETED) {
        expect($payment->paid_at)->not->toBeNull();
        expect($this->reservation->fresh()->payment_status)->toBe(PaymentStatus::PAID);
    } else {
        expect($payment->paid_at)->toBeNull();
        expect($this->reservation->fresh()->payment_status)->not->toBe(PaymentStatus::PAID);
    }
    $this->assertDatabaseCount('reservations', 1);
    Http::assertSentCount(1);
})->with([
    ['success', PaymentTransactionStatus::COMPLETED],
    ['failed', PaymentTransactionStatus::FAILED],
    ['pending', PaymentTransactionStatus::PENDING],
]);

it('preserves payment and reservation state when verification is unavailable', function () {
    Http::fake(['https://gateway.example.test/v1/transaction/verify/verify-baseline' => Http::response(['message' => 'Synthetic outage'], 503)]);
    $this->getJson('/api/payments/chapa/verify?tx_ref=verify-baseline')->assertServerError();
    expect($this->payment->fresh()->status)->toBe(PaymentTransactionStatus::INITIATED)
        ->and($this->payment->fresh()->paid_at)->toBeNull()
        ->and($this->payment->fresh()->meta)->toBe(['original' => 'preserved'])
        ->and($this->reservation->fresh()->payment_status)->toBe(PaymentStatus::PENDING);
    Http::assertSentCount(1);
});
