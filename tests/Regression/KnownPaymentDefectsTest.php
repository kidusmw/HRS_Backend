<?php

use App\Actions\Payments\Chapa\HandleChapaWebhookAction;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionStatus;
use App\Enums\RoomStatus;
use App\Models\Hotel;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\ReservationIntent;
use App\Models\Room;
use App\Models\User;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config([
        'services.chapa.base_url' => 'https://gateway.example.test/v1',
        'services.chapa.secret_key' => 'fake-regression-secret',
    ]);
    Http::preventStrayRequests();
});

it('B01 denies a non-owner refund before any provider call', function () {
    $reservation = Reservation::factory()->create(['total_amount' => 100, 'status' => 'confirmed', 'payment_status' => PaymentStatus::PAID]);
    $payment = Payment::create(['reservation_id' => $reservation->id, 'amount' => 100, 'currency' => 'ETB',
        'method' => PaymentMethod::CHAPA, 'status' => PaymentTransactionStatus::PAID, 'paid_at' => now(), 'transaction_reference' => 'foreign-refund']);
    Http::fake([
        'https://gateway.example.test/v1/transaction/refund' => Http::response(['data' => ['status' => 'refunded']]),
    ]);
    $response = $this->actingAs(User::factory()->create(), 'sanctum')
        ->postJson("/api/customer/payments/{$payment->id}/refund", ['reason' => 'Test']);
    Http::assertNothingSent();
    expect($response->status())->toBeIn([403, 404])
        ->and($payment->fresh()->status)->toBe(PaymentTransactionStatus::PAID)
        ->and($reservation->fresh()->payment_status)->toBe(PaymentStatus::PAID);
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
            'data' => ['status' => 'pending', 'amount' => 100, 'currency' => 'ETB'],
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

it('B03 allocates another room when the first eligible room overlaps', function (bool $blockFirst) {
    config(['services.chapa.webhook_secret' => 'test-secret']);
    $hotel = Hotel::factory()->create();
    $first = Room::factory()->create(['hotel_id' => $hotel->id, 'type' => 'Standard', 'status' => RoomStatus::AVAILABLE, 'price' => 50]);
    $second = Room::factory()->create(['hotel_id' => $hotel->id, 'type' => 'Standard', 'status' => RoomStatus::AVAILABLE, 'price' => 50]);
    $start = now()->addDay()->toDateString();
    $end = now()->addDays(3)->toDateString();
    $blocked = $blockFirst ? $first : $second;
    $free = $blockFirst ? $second : $first;
    Reservation::factory()->create(['room_id' => $blocked->id, 'status' => 'confirmed', 'check_in' => $start, 'check_out' => $end, 'total_amount' => 100]);
    $intent = ReservationIntent::create(['user_id' => User::factory()->create()->id, 'hotel_id' => $hotel->id,
        'room_type' => 'Standard', 'check_in' => $start, 'check_out' => $end, 'nights' => 2,
        'total_amount' => 100, 'currency' => 'ETB', 'status' => 'pending', 'expires_at' => now()->addDay()]);
    $payment = Payment::create(['reservation_intent_id' => $intent->id, 'amount' => 100, 'currency' => 'ETB',
        'method' => PaymentMethod::CHAPA, 'status' => PaymentTransactionStatus::INITIATED, 'transaction_reference' => 'alternate-room']);
    Http::fake([
        'https://gateway.example.test/v1/transaction/verify/alternate-room' => Http::response([
            'data' => ['status' => 'success', 'amount' => 100, 'currency' => 'ETB'],
        ]),
    ]);
    $event = ['tx_ref' => 'alternate-room'];
    $body = json_encode($event, JSON_THROW_ON_ERROR);
    app(HandleChapaWebhookAction::class)->execute($event, [hash_hmac('sha256', $body, 'test-secret')], $body);
    Http::assertSentCount(1);
    expect($payment->fresh()->reservation?->room_id)->toBe($free->id)
        ->and(Reservation::count())->toBe(2);
})->with(['first inserted blocked' => [true], 'second inserted blocked' => [false]]);
