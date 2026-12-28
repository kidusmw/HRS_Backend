<?php

use App\Actions\Payments\Chapa\RefundChapaPaymentAction;
use App\DTO\Payments\Chapa\RefundChapaPaymentRequestDto;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionStatus;
use App\Exceptions\Payments\ChapaRequestFailedException;
use App\Models\Payment;
use App\Models\Reservation;
use Illuminate\Support\Facades\Http;

it('T03 never records a terminal refund from an unconfirmed provider result', function (array $body) {
    config(['services.chapa.base_url' => 'https://gateway.example.test/v1', 'services.chapa.secret_key' => 'fake-refund-key']);
    Http::preventStrayRequests();
    Http::fake(['https://gateway.example.test/v1/refund/provider-ambiguous' => Http::response($body, 200)]);
    $reservation = Reservation::factory()->create(['total_amount' => 100, 'status' => 'confirmed', 'payment_status' => PaymentStatus::PAID]);
    $payment = Payment::create(['reservation_id' => $reservation->id, 'amount' => 100, 'currency' => 'ETB',
        'method' => PaymentMethod::CHAPA, 'status' => PaymentTransactionStatus::PAID,
        'transaction_reference' => 'ambiguous-refund', 'paid_at' => now()->subHour(),
        'meta' => ['chapa_verification' => ['data' => ['tx_ref' => 'ambiguous-refund', 'reference' => 'provider-ambiguous', 'status' => 'success', 'amount' => '100.00', 'currency' => 'ETB']]]]);
    try {
        app(RefundChapaPaymentAction::class)->execute(new RefundChapaPaymentRequestDto($payment->id, 'Synthetic refund', $reservation->user_id));
    } catch (ChapaRequestFailedException $e) {
        // Explicit provider/business rejection is acceptable; arbitrary errors are not.
    }
    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => $request->method() === 'POST' && $request->url() === 'https://gateway.example.test/v1/refund/provider-ambiguous');
    expect($payment->fresh()->status)->not->toBe(PaymentTransactionStatus::REFUNDED)
        ->and($reservation->fresh()->payment_status)->not->toBe(PaymentStatus::REFUNDED);
    expect($payment->fresh()->meta ?? [])->not->toHaveKey('refunded_at');
})->with([
    'failed' => [['data' => ['status' => 'failed']]],
    'pending' => [['data' => ['status' => 'pending']]],
    'missing' => [['data' => []]],
]);
