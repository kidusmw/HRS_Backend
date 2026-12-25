<?php

use App\Actions\Payments\Chapa\HandleChapaWebhookAction;
use App\Enums\PaymentMethod;
use App\Enums\PaymentTransactionStatus;
use App\Models\Hotel;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\ReservationIntent;
use App\Models\User;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config([
        'services.chapa.base_url' => 'https://gateway.example.test/v1',
        'services.chapa.secret_key' => 'fake-regression-secret',
    ]);
    Http::preventStrayRequests();
});

it('B06 preserves a pending intent for a pending provider result', function () {
    config(['services.chapa.webhook_secret' => 'test-secret']);
    $hotel = Hotel::factory()->create();
    $intent = ReservationIntent::create(['user_id' => User::factory()->create()->id, 'hotel_id' => $hotel->id,
        'room_type' => 'Standard', 'check_in' => now()->addDay()->toDateString(), 'check_out' => now()->addDays(2)->toDateString(),
        'nights' => 1, 'total_amount' => 100, 'currency' => 'ETB', 'status' => 'pending']);
    $payment = Payment::create(['reservation_intent_id' => $intent->id, 'amount' => 100, 'currency' => 'ETB',
        'method' => PaymentMethod::CHAPA, 'status' => PaymentTransactionStatus::INITIATED, 'transaction_reference' => 'pending-ref']);
    Http::fake([
        'https://gateway.example.test/v1/transaction/verify/pending-ref' => Http::response([
            'data' => ['tx_ref' => 'pending-ref', 'status' => 'pending', 'amount' => 100, 'currency' => 'ETB'],
        ]),
    ]);
    $event = ['tx_ref' => 'pending-ref'];
    $body = json_encode($event, JSON_THROW_ON_ERROR);
    app(HandleChapaWebhookAction::class)->execute($event, [hash_hmac('sha256', $body, 'test-secret')], $body);
    Http::assertSentCount(1);
    expect($payment->fresh()->status)->toBe(PaymentTransactionStatus::PENDING)
        ->and($intent->fresh()->status)->toBe('pending')
        ->and(Reservation::count())->toBe(0);
});

