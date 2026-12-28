<?php

use App\Actions\Payments\Chapa\RefundChapaPaymentAction;
use App\DTO\Payments\Chapa\RefundChapaPaymentRequestDto;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionStatus;
use App\Exceptions\Payments\ChapaRequestFailedException;
use App\Exceptions\Payments\PaymentNotCompletedException;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 1, 10)->startOfDay());
    config([
        'services.chapa.base_url' => 'https://gateway.example.test/v1',
        'services.chapa.secret_key' => 'fake-refund-integrity-key',
    ]);
    Http::preventStrayRequests();
    $this->reservation = Reservation::factory()->create([
        'total_amount' => 200, 'status' => 'confirmed', 'payment_status' => PaymentStatus::PAID,
    ]);
    $this->payment = Payment::create([
        'reservation_id' => $this->reservation->id,
        'amount' => 200, 'currency' => 'ETB', 'method' => PaymentMethod::CHAPA,
        'status' => PaymentTransactionStatus::PAID, 'paid_at' => now()->subHour(),
        'transaction_reference' => 'merchant-payment',
        'meta' => ['original' => 'preserve', 'chapa_verification' => [
            'status' => 'success', 'data' => [
                'tx_ref' => 'merchant-payment', 'reference' => 'provider-payment',
                'amount' => '200.00', 'currency' => 'ETB', 'status' => 'success',
            ],
        ]],
    ]);
    $this->dto = new RefundChapaPaymentRequestDto($this->payment->id, 'Synthetic refund', $this->reservation->user_id);
});

function cp03RefundBody(string $status, string $amount = '200.00', string $currency = 'ETB', string $paymentReference = 'provider-payment'): array
{
    return ['status' => 'success', 'data' => [
        'ref_id' => 'provider-refund', 'payment_reference' => $paymentReference,
        'amount' => $amount, 'currency' => $currency, 'status' => $status,
    ]];
}

function cp03RefundVerification(string $status, string $amount = '200.00', string $currency = 'ETB', string $paymentReference = 'provider-payment'): array
{
    $body = cp03RefundBody($status, $amount, $currency, $paymentReference);
    $body['data']['merchant_reference'] = Payment::where('transaction_reference', 'merchant-payment')->sole()->meta['refund_claim']['merchant_reference'];

    return $body;
}

function cp03TryRefund(RefundChapaPaymentRequestDto $dto): void
{
    try {
        app(RefundChapaPaymentAction::class)->execute($dto);
    } catch (ChapaRequestFailedException|PaymentNotCompletedException $exception) {
        // Domain rejection is acceptable for a nonterminal/uncertain result.
        // Arbitrary runtime errors are not swallowed.
    }
}

it('T03 uses the provider payment reference, explicit amount and unique refund request reference', function () {
    $outerLevel = DB::transactionLevel();
    $observedLevel = null;
    $observe = function () use (&$observedLevel) {
        $observedLevel = DB::transactionLevel();

        return Http::response(cp03RefundBody('refunded'));
    };
    Http::fake([
        // Legacy route is a deliberate compatibility probe for the RED candidate.
        // The assertion below requires the documented endpoint, not this route.
        'https://gateway.example.test/v1/transaction/refund' => $observe,
        'https://gateway.example.test/v1/refund/provider-payment' => $observe,
        'https://gateway.example.test/v1/refund/provider-refund/verify' => fn () => Http::response(cp03RefundVerification('refunded')),
    ]);

    app(RefundChapaPaymentAction::class)->execute($this->dto);
    Http::assertSent(fn ($request) => $request->method() === 'POST'
        && $request->url() === 'https://gateway.example.test/v1/refund/provider-payment'
        && (string) $request['amount'] === '200.00'
        && $request['reason'] === 'Synthetic refund'
        && is_string($request['reference']) && $request['reference'] !== '');
    expect($observedLevel)->toBe($outerLevel)
        ->and($this->payment->fresh()->status)->toBe(PaymentTransactionStatus::REFUNDED)
        ->and($this->reservation->fresh()->payment_status)->toBe(PaymentStatus::REFUNDED);
    expect(Http::recorded(fn ($request) => $request->method() === 'POST'))->toHaveCount(1);
});

it('T03 does not mark a refund terminal from nonterminal or inconsistent evidence', function (string $status, string $amount, string $currency, string $providerPayment) {
    $body = cp03RefundBody($status, $amount, $currency, $providerPayment);
    Http::fake([
        'https://gateway.example.test/v1/transaction/refund' => Http::response($body),
        'https://gateway.example.test/v1/refund/provider-payment' => Http::response($body),
        'https://gateway.example.test/v1/refund/provider-refund/verify' => fn () => Http::response(cp03RefundVerification($status, $amount, $currency, $providerPayment)),
    ]);
    cp03TryRefund($this->dto);
    expect(Http::recorded(fn ($request) => $request->method() === 'POST'))->toHaveCount(1);
    expect($this->payment->fresh()->status)->toBe(PaymentTransactionStatus::PAID)
        ->and($this->reservation->fresh()->payment_status)->toBe(PaymentStatus::PAID)
        ->and($this->payment->fresh()->meta)->not->toHaveKey('refunded_at')
        ->and($this->payment->fresh()->meta['original'])->toBe('preserve');
})->with([
    'initiated' => ['initiated', '200.00', 'ETB', 'provider-payment'],
    'processing' => ['processing', '200.00', 'ETB', 'provider-payment'],
    'reversed' => ['reversed', '200.00', 'ETB', 'provider-payment'],
    'wrong amount' => ['refunded', '199.99', 'ETB', 'provider-payment'],
    'wrong currency' => ['refunded', '200.00', 'USD', 'provider-payment'],
    'wrong provider payment' => ['refunded', '200.00', 'ETB', 'unrelated-payment'],
]);

it('T03 retains a durable refund claim after an ambiguous timeout and forbids another POST', function () {
    Http::fake([
        'https://gateway.example.test/v1/transaction/refund' => Http::failedConnection(),
        'https://gateway.example.test/v1/refund/provider-payment' => Http::failedConnection(),
    ]);
    $paidAt = $this->payment->paid_at;
    cp03TryRefund($this->dto);
    expect($this->payment->fresh()->status)->toBe(PaymentTransactionStatus::PAID)
        ->and($this->payment->fresh()->meta['original'])->toBe('preserve')
        ->and($this->payment->fresh()->paid_at->eq($paidAt))->toBeTrue();
    cp03TryRefund($this->dto);
    Http::assertSentCount(1);
    expect($this->reservation->fresh()->payment_status)->toBe(PaymentStatus::PAID);
});

it('T03 resumes an accepted refund by verification without issuing another POST', function () {
    $verificationCalls = 0;
    Http::fake([
        'https://gateway.example.test/v1/transaction/refund' => Http::response(cp03RefundBody('initiated')),
        'https://gateway.example.test/v1/refund/provider-payment' => Http::response(cp03RefundBody('initiated')),
        'https://gateway.example.test/v1/refund/provider-refund/verify' => function () use (&$verificationCalls) {
            return Http::response(cp03RefundVerification(++$verificationCalls === 1 ? 'processing' : 'refunded'));
        },
    ]);
    cp03TryRefund($this->dto);
    expect($this->payment->fresh()->status)->toBe(PaymentTransactionStatus::PAID)
        ->and($this->reservation->fresh()->payment_status)->toBe(PaymentStatus::PAID);
    // Bounded repeated recovery calls cover either an immediate verification
    // after POST or deferred verification on a subsequent request.
    for ($i = 0; $i < 2 && $this->payment->fresh()->status !== PaymentTransactionStatus::REFUNDED; $i++) {
        cp03TryRefund($this->dto);
    }
    expect(Http::recorded(fn ($request) => $request->method() === 'POST'))->toHaveCount(1);
    Http::assertSent(fn ($request) => $request->method() === 'GET'
        && $request->url() === 'https://gateway.example.test/v1/refund/provider-refund/verify');
    expect($this->payment->fresh()->status)->toBe(PaymentTransactionStatus::REFUNDED)
        ->and($this->reservation->fresh()->payment_status)->toBe(PaymentStatus::REFUNDED)
        ->and($this->payment->fresh()->meta['original'])->toBe('preserve');
});

it('T03 retries local refund finalization using the accepted ID after a reservation write fails', function () {
    $fail = true;
    Reservation::updating(function (Reservation $reservation) use (&$fail) {
        if ($fail && $reservation->payment_status === PaymentStatus::REFUNDED) {
            throw new RuntimeException('Synthetic refund aggregate write failure');
        }
    });
    Http::fake([
        'https://gateway.example.test/v1/refund/provider-payment' => Http::response(['status' => 'success', 'data' => ['ref_id' => 'provider-refund']]),
        'https://gateway.example.test/v1/refund/provider-refund/verify' => fn () => Http::response(cp03RefundVerification('refunded')),
    ]);
    $paidAt = $this->payment->paid_at;
    expect(fn () => app(RefundChapaPaymentAction::class)->execute($this->dto))
        ->toThrow(RuntimeException::class, 'Synthetic refund aggregate write failure');
    $claim = $this->payment->fresh()->meta['refund_claim'];
    expect($claim['state'])->toBe('accepted')
        ->and($claim['provider_refund_id'])->toBe('provider-refund')
        ->and($this->payment->fresh()->status)->toBe(PaymentTransactionStatus::PAID)
        ->and($this->reservation->fresh()->payment_status)->toBe(PaymentStatus::PAID);
    $fail = false;
    // Recovery is still permitted after the original initiation window closes.
    $this->travel(25)->hours();
    app(RefundChapaPaymentAction::class)->execute($this->dto);
    expect(Http::recorded(fn ($request) => $request->method() === 'POST'))->toHaveCount(1);
    expect(Http::recorded(fn ($request) => $request->method() === 'GET'))->toHaveCount(2);
    expect($this->payment->fresh()->status)->toBe(PaymentTransactionStatus::REFUNDED)
        ->and($this->reservation->fresh()->payment_status)->toBe(PaymentStatus::REFUNDED)
        ->and($this->payment->fresh()->paid_at->eq($paidAt))->toBeTrue()
        ->and($this->payment->fresh()->meta['refund_claim']['merchant_reference'])->toBe($claim['merchant_reference']);
});

it('T03 rejects mismatched refund verification evidence even when initiation was accepted', function (string $field, string $value) {
    Http::fake([
        'https://gateway.example.test/v1/refund/provider-payment' => Http::response(['status' => 'success', 'data' => ['ref_id' => 'provider-refund']]),
        'https://gateway.example.test/v1/refund/provider-refund/verify' => function () use ($field, $value) {
            $body = cp03RefundVerification('refunded');
            $body['data'][$field] = $value;

            return Http::response($body);
        },
    ]);
    expect(fn () => app(RefundChapaPaymentAction::class)->execute($this->dto))->toThrow(ChapaRequestFailedException::class);
    Http::assertSentCount(2);
    expect($this->payment->fresh()->status)->toBe(PaymentTransactionStatus::PAID)
        ->and($this->reservation->fresh()->payment_status)->toBe(PaymentStatus::PAID)
        ->and($this->payment->fresh()->meta['refund_claim']['state'])->toBe('verification_required')
        ->and($this->payment->fresh()->meta['refund_claim']['provider_refund_id'])->toBe('provider-refund')
        ->and($this->payment->fresh()->meta)->not->toHaveKey('refunded_at');
})->with([
    'refund ID' => ['ref_id', 'unrelated-refund'],
    'merchant reference' => ['merchant_reference', 'unrelated-merchant'],
    'payment reference' => ['payment_reference', 'unrelated-payment'],
    'amount' => ['amount', '199.99'],
    'currency' => ['currency', 'USD'],
]);

it('T03 revalidates the authorized actor before claiming a refund even if ownership changed after DTO creation', function () {
    $this->reservation->update(['user_id' => User::factory()->create()->id]);
    Http::fake();
    expect(fn () => app(RefundChapaPaymentAction::class)->execute($this->dto))
        ->toThrow(HttpResponseException::class);
    Http::assertNothingSent();
    expect($this->payment->fresh()->status)->toBe(PaymentTransactionStatus::PAID)
        ->and($this->payment->fresh()->meta)->not->toHaveKey('refund_claim');
});

it('T03 does not guess the provider refund target for a historical payment without verified provider evidence', function () {
    $this->payment->update(['meta' => ['original' => 'preserve']]);
    Http::fake();
    expect(fn () => app(RefundChapaPaymentAction::class)->execute($this->dto))->toThrow(ChapaRequestFailedException::class);
    Http::assertNothingSent();
    expect($this->payment->fresh()->status)->toBe(PaymentTransactionStatus::PAID)
        ->and($this->payment->fresh()->meta)->toBe(['original' => 'preserve']);
});
