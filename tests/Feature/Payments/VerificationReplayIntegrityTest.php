<?php

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionStatus;
use App\Models\Hotel;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\ReservationIntent;
use App\Models\User;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 1, 10)->startOfDay());
    config(['services.chapa.base_url' => 'https://gateway.example.test/v1', 'services.chapa.secret_key' => 'fake-verify-key']);
    Http::preventStrayRequests();
});

it('T02 handles pending verification before reservation fulfillment without a server error', function () {
    $intent = ReservationIntent::create(['hotel_id' => Hotel::factory()->create()->id,
        'user_id' => User::factory()->create()->id, 'room_type' => 'Standard', 'check_in' => '2026-01-11',
        'check_out' => '2026-01-13', 'nights' => 2, 'total_amount' => 200, 'currency' => 'ETB',
        'status' => 'pending', 'expires_at' => now()->addDay()]);
    $payment = Payment::create(['reservation_intent_id' => $intent->id, 'amount' => 200, 'currency' => 'ETB',
        'method' => PaymentMethod::CHAPA, 'status' => PaymentTransactionStatus::INITIATED, 'transaction_reference' => 'intent-only']);
    Http::fake(['https://gateway.example.test/v1/transaction/verify/intent-only' => Http::response([
        'data' => ['tx_ref' => 'intent-only', 'status' => 'pending', 'amount' => 200, 'currency' => 'ETB'],
    ])]);
    $response = $this->getJson('/api/payments/chapa/verify?tx_ref=intent-only');
    Http::assertSentCount(1);
    $this->assertDatabaseCount('reservations', 0);
    expect($payment->fresh()->reservation_id)->toBeNull();
    expect($intent->fresh()->status)->toBe('pending');
    expect($response->status())->toBeLessThan(500);
});

it('T02 does not reset the original paid timestamp on a repeated success', function () {
    $reservation = Reservation::factory()->create(['total_amount' => 200, 'payment_status' => PaymentStatus::PAID]);
    $payment = Payment::create(['reservation_id' => $reservation->id, 'amount' => 200, 'currency' => 'ETB',
        'method' => PaymentMethod::CHAPA, 'status' => PaymentTransactionStatus::COMPLETED,
        'transaction_reference' => 'verify-replay', 'paid_at' => now()->subHour()]);
    $original = $payment->fresh()->paid_at;
    Http::fake(['https://gateway.example.test/v1/transaction/verify/verify-replay' => Http::response([
        'data' => ['status' => 'success', 'amount' => 200, 'currency' => 'ETB', 'tx_ref' => 'verify-replay'],
    ])]);
    $this->getJson('/api/payments/chapa/verify?tx_ref=verify-replay')->assertOk();
    expect($payment->fresh()->paid_at->eq($original))->toBeTrue();
    expect($reservation->fresh()->payment_status)->toBe(PaymentStatus::PAID);
});
