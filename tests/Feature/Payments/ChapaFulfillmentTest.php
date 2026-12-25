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

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 1, 10)->startOfDay());
    config(['services.chapa.webhook_secret' => 'test-secret']);
    $hotel = Hotel::factory()->create();
    $this->room = Room::factory()->create(['hotel_id' => $hotel->id, 'type' => 'Standard', 'status' => RoomStatus::AVAILABLE, 'price' => 100]);
    $this->owner = User::factory()->create();
    $this->intent = ReservationIntent::create(['user_id' => $this->owner->id, 'hotel_id' => $hotel->id,
        'room_type' => 'Standard', 'check_in' => '2026-01-11', 'check_out' => '2026-01-13', 'nights' => 2,
        'total_amount' => 200, 'currency' => 'ETB', 'status' => 'pending', 'expires_at' => now()->addDay()]);
    $this->payment = Payment::create(['reservation_intent_id' => $this->intent->id, 'amount' => 200, 'currency' => 'ETB',
        'method' => PaymentMethod::CHAPA, 'status' => PaymentTransactionStatus::INITIATED, 'transaction_reference' => 'test-tx']);
    $this->event = ['tx_ref' => 'test-tx'];
    $this->body = json_encode($this->event, JSON_THROW_ON_ERROR);
    $this->signatures = [hash_hmac('sha256', $this->body, 'test-secret')];
});

it('fulfills a verified payment and ignores a sequential replay', function () {
    $this->mock(ChapaClient::class, fn ($mock) => $mock->shouldReceive('verifyPayment')->with('test-tx')->once()
        ->andReturn(new VerifyChapaPaymentResponseDto('test-tx', 'success', ['data' => ['tx_ref' => 'test-tx', 'status' => 'success', 'amount' => 200, 'currency' => 'ETB']])));
    $action = app(HandleChapaWebhookAction::class);
    $action->execute($this->event, $this->signatures, $this->body);
    $paidAt = $this->payment->fresh()->paid_at;
    expect($paidAt)->not->toBeNull();
    $this->travel(1)->minutes();
    $action->execute($this->event, $this->signatures, $this->body);
    $reservation = Reservation::sole();
    expect($reservation->room_id)->toBe($this->room->id)
        ->and($reservation->user_id)->toBe($this->owner->id)
        ->and($reservation->total_amount)->toBe('200.00')
        ->and($reservation->payment_status)->toBe(PaymentStatus::PAID)
        ->and($this->payment->fresh()->reservation_id)->toBe($reservation->id)
        ->and($this->payment->fresh()->status)->toBe(PaymentTransactionStatus::PAID)
        ->and($this->payment->fresh()->paid_at->eq($paidAt))->toBeTrue()
        ->and($this->intent->fresh()->status)->toBe('confirmed');
});

it('does not create a reservation for a mismatched amount or currency', function (array $verified) {
    $this->mock(ChapaClient::class, fn ($mock) => $mock->shouldReceive('verifyPayment')->once()
        ->andReturn(new VerifyChapaPaymentResponseDto('test-tx', 'success', ['data' => $verified + ['tx_ref' => 'test-tx']])));
    app(HandleChapaWebhookAction::class)->execute($this->event, $this->signatures, $this->body);
    expect(Reservation::count())->toBe(0)
        ->and($this->payment->fresh()->reservation_id)->toBeNull()
        ->and($this->payment->fresh()->status)->not->toBe(PaymentTransactionStatus::PAID);
})->with([[['amount' => 199, 'currency' => 'ETB']], [['amount' => 200, 'currency' => 'USD']]]);

it('does not fulfill a failed payment', function () {
    $this->mock(ChapaClient::class, fn ($mock) => $mock->shouldReceive('verifyPayment')->once()
        ->andReturn(new VerifyChapaPaymentResponseDto('test-tx', 'failed', ['data' => ['tx_ref' => 'test-tx', 'amount' => 200, 'currency' => 'ETB']])));
    app(HandleChapaWebhookAction::class)->execute($this->event, $this->signatures, $this->body);
    expect(Reservation::count())->toBe(0)
        ->and($this->payment->fresh()->status)->toBe(PaymentTransactionStatus::FAILED)
        ->and($this->intent->fresh()->status)->toBe('failed');
});

it('restricts payment polling to the owner', function () {
    $this->mock(ChapaClient::class, fn ($mock) => $mock->shouldNotReceive('verifyPayment'));
    $this->actingAs($this->owner, 'sanctum')->getJson('/api/customer/payments/status?tx_ref=test-tx')
        ->assertOk()->assertJsonPath('data.payment_status', 'initiated')->assertJsonPath('data.intent_status', 'pending');
    $this->actingAs(User::factory()->create(), 'sanctum')->getJson('/api/customer/payments/status?tx_ref=test-tx')->assertNotFound();
});
