<?php

use App\Actions\Payments\Chapa\RefundChapaPaymentAction;
use App\DTO\Payments\Chapa\RefundChapaPaymentRequestDto;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionStatus;
use App\Exceptions\Payments\ChapaRequestFailedException;
use App\Exceptions\Payments\PaymentNotCompletedException;
use App\Exceptions\Payments\PaymentRefundWindowExpiredException;
use App\Models\Payment;
use App\Models\Reservation;
use App\Services\Chapa\ChapaClient;

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 1, 10)->startOfDay());
    $this->reservation = Reservation::factory()->create(['total_amount' => 100, 'payment_status' => PaymentStatus::PAID]);
    $this->payment = Payment::create(['reservation_id' => $this->reservation->id, 'amount' => 100, 'currency' => 'ETB',
        'method' => PaymentMethod::CHAPA, 'status' => PaymentTransactionStatus::PAID, 'paid_at' => now()->subHour(), 'transaction_reference' => 'refund-test',
        'meta' => ['chapa_verification' => ['data' => ['tx_ref' => 'refund-test', 'reference' => 'provider-refund-test', 'status' => 'success', 'amount' => '100.00', 'currency' => 'ETB']]]]);
    $this->dto = new RefundChapaPaymentRequestDto($this->payment->id, 'Test reason', $this->reservation->user_id);
});

it('rejects ineligible payment states without calling the provider', function (PaymentTransactionStatus $status) {
    $this->payment->update(['status' => $status]);
    $this->mock(ChapaClient::class, fn ($mock) => $mock->shouldNotReceive('refund'));
    expect(fn () => app(RefundChapaPaymentAction::class)->execute($this->dto))->toThrow(PaymentNotCompletedException::class);
    expect($this->payment->fresh()->status)->toBe($status);
})->with([PaymentTransactionStatus::INITIATED, PaymentTransactionStatus::PENDING, PaymentTransactionStatus::FAILED, PaymentTransactionStatus::REFUNDED]);

it('rejects expired or unrecorded refund eligibility timestamps', function (bool $missing) {
    $this->payment->update(['paid_at' => $missing ? null : now()->subHours(25)]);
    $this->mock(ChapaClient::class, fn ($mock) => $mock->shouldNotReceive('refund'));
    expect(fn () => app(RefundChapaPaymentAction::class)->execute($this->dto))->toThrow(PaymentRefundWindowExpiredException::class);
    expect($this->payment->fresh()->status)->toBe(PaymentTransactionStatus::PAID);
})->with([true, false]);

it('records a successful refund in both financial records', function () {
    $reference = null;
    $mock = $this->mock(ChapaClient::class);
    $mock->shouldReceive('refund')->withArgs(function ($provider, $reason, $amount, $merchant) use (&$reference) {
        $reference = $merchant;

        return $provider === 'provider-refund-test' && $reason === 'Test reason' && $amount === '100.00' && is_string($merchant);
    })->once()->andReturn(['status' => 'success', 'data' => ['ref_id' => 'refund-id']]);
    $mock->shouldReceive('verifyRefund')->with('refund-id')->once()->andReturnUsing(function () use (&$reference) {
        return ['status' => 'success', 'data' => ['ref_id' => 'refund-id', 'payment_reference' => 'provider-refund-test',
            'merchant_reference' => $reference, 'amount' => '100.00', 'currency' => 'ETB', 'status' => 'refunded']];
    });
    app(RefundChapaPaymentAction::class)->execute($this->dto);
    expect($this->payment->fresh()->status)->toBe(PaymentTransactionStatus::REFUNDED)
        ->and($this->reservation->fresh()->payment_status)->toBe(PaymentStatus::REFUNDED);
});

it('does not mark a payment refunded when the provider rejects the request', function () {
    $this->mock(ChapaClient::class, fn ($mock) => $mock->shouldReceive('refund')->once()->andThrow(new ChapaRequestFailedException('Rejected')));
    expect(fn () => app(RefundChapaPaymentAction::class)->execute($this->dto))->toThrow(ChapaRequestFailedException::class);
    expect($this->payment->fresh()->status)->toBe(PaymentTransactionStatus::PAID)
        ->and($this->reservation->fresh()->payment_status)->toBe(PaymentStatus::PAID);
});
