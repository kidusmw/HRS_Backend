<?php

use App\Actions\Payments\Chapa\InitiatePaymentForIntentAction;
use App\DTO\Payments\Chapa\CreatePaymentForIntentDto;
use App\Enums\PaymentMethod;
use App\Enums\PaymentTransactionStatus;
use App\Models\Hotel;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\ReservationIntent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 1, 10)->startOfDay());
    config([
        'services.chapa.base_url' => 'https://gateway.example.test/v1',
        'services.chapa.secret_key' => 'fake-cp03-init-key',
    ]);
    Http::preventStrayRequests();
    $this->intent = ReservationIntent::create([
        'hotel_id' => Hotel::factory()->create()->id,
        'user_id' => User::factory()->create()->id,
        'room_type' => 'Standard',
        'check_in' => '2026-01-11',
        'check_out' => '2026-01-13',
        'nights' => 2,
        'total_amount' => 200,
        'currency' => 'ETB',
        'status' => 'pending',
        'expires_at' => now()->addHour(),
    ]);
});

function cp03CheckoutDto(ReservationIntent $intent, float $amount = 200, string $currency = 'ETB', string $reference = 'cp03-init'): CreatePaymentForIntentDto
{
    return new CreatePaymentForIntentDto(
        $intent->id,
        $reference,
        $amount,
        $currency,
        'https://app.example.test/webhook',
        'https://app.example.test/return?tx_ref='.$reference,
    );
}

function cp03CheckoutResponse(): array
{
    return ['status' => 'success', 'data' => [
        'checkout_url' => 'https://checkout.example.test/cp03-init',
        'status' => 'pending',
    ]];
}

it('T19 rejects a checkout at or after its intent expiry without provider traffic', function (int $seconds) {
    $this->intent->update(['expires_at' => now()->addSeconds($seconds)]);
    Http::fake(['https://gateway.example.test/v1/transaction/initialize' => Http::response(cp03CheckoutResponse())]);

    $error = null;
    try {
        app(InitiatePaymentForIntentAction::class)->execute(cp03CheckoutDto($this->intent));
    } catch (Exception $exception) {
        $error = $exception;
    }

    Http::assertNothingSent();
    expect($error)->not->toBeNull();
    $this->assertDatabaseCount('payments', 0);
    $this->assertDatabaseCount('reservations', 0);
})->with(['exact boundary' => [0], 'past boundary' => [-1]]);

it('T19 rejects checkout money inconsistent with the stored quote without provider traffic', function (float $amount, string $currency) {
    Http::fake(['https://gateway.example.test/v1/transaction/initialize' => Http::response(cp03CheckoutResponse())]);
    $error = null;
    try {
        app(InitiatePaymentForIntentAction::class)->execute(cp03CheckoutDto($this->intent, $amount, $currency));
    } catch (Exception $exception) {
        $error = $exception;
    }

    Http::assertNothingSent();
    expect($error)->not->toBeNull();
    $this->assertDatabaseCount('payments', 0);
    $this->assertDatabaseCount('reservations', 0);
})->with([
    'underpayment' => [199.99, 'ETB'],
    'wrong currency' => [200.00, 'USD'],
    'excess precision' => [200.001, 'ETB'],
]);

it('T04 keeps checkout correlation after an ambiguous provider timeout and refuses blind replay', function () {
    Http::fake(['https://gateway.example.test/v1/transaction/initialize' => Http::failedConnection()]);
    $action = app(InitiatePaymentForIntentAction::class);
    $dto = cp03CheckoutDto($this->intent);

    expect(fn () => $action->execute($dto))->toThrow(\App\Exceptions\Payments\ChapaRequestFailedException::class);
    Http::assertSentCount(1);
    $payment = Payment::where('transaction_reference', 'cp03-init')->first();
    expect($payment)->not->toBeNull();
    expect($payment->reservation_intent_id)->toBe($this->intent->id)
        ->and($payment->method)->toBe(PaymentMethod::CHAPA)
        ->and($payment->amount)->toBe('200.00')
        ->and($payment->currency)->toBe('ETB')
        ->and($payment->paid_at)->toBeNull()
        ->and($payment->status)->not->toBeIn([PaymentTransactionStatus::PAID, PaymentTransactionStatus::COMPLETED]);
    $this->assertDatabaseCount('reservations', 0);

    expect(fn () => $action->execute($dto))->toThrow(Exception::class);
    Http::assertSentCount(1);
    $this->assertDatabaseCount('payments', 1);
    expect($payment->fresh()->id)->toBe($payment->id);
});

it('T04 completes initialization outside the local correlation transaction and replays a known checkout', function () {
    $outerLevel = DB::transactionLevel();
    $observedLevel = null;
    $observedPayment = null;
    Http::fake(['https://gateway.example.test/v1/transaction/initialize' => function () use (&$observedLevel, &$observedPayment) {
        $observedLevel = DB::transactionLevel();
        $observedPayment = Payment::where('transaction_reference', 'cp03-init')->first();

        return Http::response(cp03CheckoutResponse());
    }]);
    $action = app(InitiatePaymentForIntentAction::class);
    $dto = cp03CheckoutDto($this->intent);
    $first = $action->execute($dto);
    Http::assertSentCount(1);
    expect($observedPayment)->not->toBeNull();
    expect($observedLevel)->toBe($outerLevel)
        ->and($first->txRef)->toBe('cp03-init')
        ->and($first->checkoutUrl)->toBe('https://checkout.example.test/cp03-init');

    $second = $action->execute($dto);
    Http::assertSentCount(1);
    expect($second->txRef)->toBe($first->txRef)
        ->and($second->checkoutUrl)->toBe($first->checkoutUrl)
        ->and($second->status)->toBe($first->status);
    $this->assertDatabaseCount('payments', 1);
    $this->assertDatabaseCount('reservations', 0);
});

it('T04 refuses a second distinct reference on an intent with an unresolved initialization', function () {
    Http::fake(['https://gateway.example.test/v1/transaction/initialize' => Http::failedConnection()]);
    $action = app(InitiatePaymentForIntentAction::class);
    expect(fn () => $action->execute(cp03CheckoutDto($this->intent)))->toThrow(\App\Exceptions\Payments\ChapaRequestFailedException::class);
    Http::assertSentCount(1);
    expect(fn () => $action->execute(cp03CheckoutDto($this->intent, reference: 'cp03-other')))->toThrow(Exception::class);
    Http::assertSentCount(1);
    $this->assertDatabaseCount('payments', 1);
    expect(Payment::sole()->transaction_reference)->toBe('cp03-init');
});
