<?php

use App\Actions\Payments\Chapa\HandleChapaWebhookAction;
use App\DTO\Payments\Chapa\VerifyChapaPaymentResponseDto;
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
use App\Services\Chapa\ChapaClient;

it('B01 denies a non-owner refund before any provider call', function () {
    $reservation = Reservation::factory()->create(['payment_status' => PaymentStatus::PAID]);
    $payment = Payment::create(['reservation_id' => $reservation->id, 'amount' => 100, 'currency' => 'ETB',
        'method' => PaymentMethod::CHAPA, 'status' => PaymentTransactionStatus::PAID, 'paid_at' => now(), 'transaction_reference' => 'foreign-refund']);
    $this->mock(ChapaClient::class, fn ($mock) => $mock->shouldNotReceive('refund'));
    $response = $this->actingAs(User::factory()->create(), 'sanctum')
        ->postJson("/api/customer/payments/{$payment->id}/refund", ['reason' => 'Test']);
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
    $this->mock(ChapaClient::class, fn ($mock) => $mock->shouldReceive('verifyPayment')->once()
        ->andReturn(new VerifyChapaPaymentResponseDto('pending-ref', 'pending', ['data' => ['amount' => 100, 'currency' => 'ETB']])));
    $event = ['tx_ref' => 'pending-ref'];
    $body = json_encode($event, JSON_THROW_ON_ERROR);
    app(HandleChapaWebhookAction::class)->execute($event, [hash_hmac('sha256', $body, 'test-secret')], $body);
    expect($payment->fresh()->status)->toBe(PaymentTransactionStatus::PENDING)
        ->and($intent->fresh()->status)->toBe('pending')
        ->and(Reservation::count())->toBe(0);
});

it('B03 allocates another room when the first eligible room overlaps', function () {
    config(['services.chapa.webhook_secret' => 'test-secret']);
    $hotel = Hotel::factory()->create();
    $first = Room::factory()->create(['hotel_id' => $hotel->id, 'type' => 'Standard', 'status' => RoomStatus::AVAILABLE]);
    $second = Room::factory()->create(['hotel_id' => $hotel->id, 'type' => 'Standard', 'status' => RoomStatus::AVAILABLE]);
    $start = now()->addDay()->toDateString();
    $end = now()->addDays(3)->toDateString();
    Reservation::factory()->create(['room_id' => $first->id, 'status' => 'confirmed', 'check_in' => $start, 'check_out' => $end]);
    $intent = ReservationIntent::create(['user_id' => User::factory()->create()->id, 'hotel_id' => $hotel->id,
        'room_type' => 'Standard', 'check_in' => $start, 'check_out' => $end, 'nights' => 2,
        'total_amount' => 100, 'currency' => 'ETB', 'status' => 'pending', 'expires_at' => now()->addDay()]);
    $payment = Payment::create(['reservation_intent_id' => $intent->id, 'amount' => 100, 'currency' => 'ETB',
        'method' => PaymentMethod::CHAPA, 'status' => PaymentTransactionStatus::INITIATED, 'transaction_reference' => 'alternate-room']);
    $this->mock(ChapaClient::class, fn ($mock) => $mock->shouldReceive('verifyPayment')->once()
        ->andReturn(new VerifyChapaPaymentResponseDto('alternate-room', 'success', ['data' => ['amount' => 100, 'currency' => 'ETB']])));
    $event = ['tx_ref' => 'alternate-room'];
    $body = json_encode($event, JSON_THROW_ON_ERROR);
    app(HandleChapaWebhookAction::class)->execute($event, [hash_hmac('sha256', $body, 'test-secret')], $body);
    expect($payment->fresh()->reservation?->room_id)->toBe($second->id)
        ->and(Reservation::count())->toBe(2);
});
