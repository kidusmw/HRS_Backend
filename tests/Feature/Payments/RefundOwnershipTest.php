<?php

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionStatus;
use App\Models\Hotel;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\ReservationIntent;
use App\Models\Room;
use App\Models\User;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 1, 10)->startOfDay());
    config(['services.chapa.base_url' => 'https://gateway.example.test/v1', 'services.chapa.secret_key' => 'fake-refund-key']);
    Http::preventStrayRequests();
    Http::fake([
        'https://gateway.example.test/v1/refund/provider-ownership' => Http::response(['status' => 'success', 'data' => ['ref_id' => 'ownership-refund-id']]),
        'https://gateway.example.test/v1/refund/ownership-refund-id/verify' => function () {
            $claim = Payment::where('transaction_reference', 'refund-ownership')->sole()->meta['refund_claim'];

            return Http::response(['status' => 'success', 'data' => ['ref_id' => 'ownership-refund-id',
                'payment_reference' => 'provider-ownership', 'merchant_reference' => $claim['merchant_reference'],
                'amount' => '100.00', 'currency' => 'ETB', 'status' => 'refunded']]);
        },
    ]);
    $this->owner = User::factory()->create();
    $this->other = User::factory()->create();
    $this->hotel = Hotel::factory()->create();
    $this->room = Room::factory()->create(['hotel_id' => $this->hotel->id, 'price' => 50]);
    $this->makePayment = function (?User $reservationOwner, ?User $intentOwner): Payment {
        $reservation = $reservationOwner ? Reservation::factory()->create([
            'user_id' => $reservationOwner->id, 'room_id' => $this->room->id, 'status' => 'confirmed',
            'check_in' => '2026-01-11', 'check_out' => '2026-01-13',
            'total_amount' => 100, 'payment_status' => PaymentStatus::PAID,
        ]) : null;
        $intent = $intentOwner ? ReservationIntent::create([
            'user_id' => $intentOwner->id, 'hotel_id' => $this->hotel->id, 'room_type' => $this->room->type,
            'check_in' => '2026-01-11', 'check_out' => '2026-01-13', 'nights' => 2,
            'total_amount' => 100, 'currency' => 'ETB', 'status' => 'confirmed', 'expires_at' => now()->addDay(),
        ]) : null;

        return Payment::create(['reservation_id' => $reservation?->id, 'reservation_intent_id' => $intent?->id,
            'amount' => 100, 'currency' => 'ETB', 'method' => PaymentMethod::CHAPA,
            'status' => PaymentTransactionStatus::PAID, 'paid_at' => now()->subHour(),
            'transaction_reference' => 'refund-ownership',
            'meta' => ['chapa_verification' => ['data' => ['tx_ref' => 'refund-ownership', 'reference' => 'provider-ownership', 'status' => 'success', 'amount' => '100.00', 'currency' => 'ETB']]]]);
    };
});

it('B01 permits an owner to refund an owned payment', function (bool $reservation, bool $intent) {
    $payment = ($this->makePayment)($reservation ? $this->owner : null, $intent ? $this->owner : null);
    $this->actingAs($this->owner, 'sanctum')
        ->postJson("/api/customer/payments/{$payment->id}/refund", ['reason' => 'Test'])->assertOk();
    Http::assertSentCount(2);
    Http::assertSent(fn ($request) => $request->method() === 'POST' && $request->url() === 'https://gateway.example.test/v1/refund/provider-ownership');
    Http::assertSent(fn ($request) => $request->method() === 'GET' && $request->url() === 'https://gateway.example.test/v1/refund/ownership-refund-id/verify');
    expect($payment->fresh()->status)->toBe(PaymentTransactionStatus::REFUNDED);
    if ($reservation) {
        expect($payment->fresh()->reservation->payment_status)->toBe(PaymentStatus::REFUNDED);
    }
    if ($intent) {
        expect($payment->fresh()->reservationIntent->status)->toBe('failed');
    }
})->with(['reservation only' => [true, false], 'intent only' => [false, true], 'both owned' => [true, true]]);

it('B01 denies a non-owner refund before any provider call', function (?string $reservation, ?string $intent) {
    $actors = ['owner' => $this->owner, 'other' => $this->other];
    $payment = ($this->makePayment)($actors[$reservation] ?? null, $actors[$intent] ?? null);
    $before = $payment->fresh()->getRawOriginal();
    $beforeReservation = $payment->reservation?->getRawOriginal();
    $beforeIntent = $payment->reservationIntent?->getRawOriginal();
    $this->actingAs($this->owner, 'sanctum')
        ->postJson("/api/customer/payments/{$payment->id}/refund", ['reason' => 'Test'])
        ->assertNotFound()->assertExactJson(['message' => 'Payment not found']);
    Http::assertNothingSent();
    expect($payment->fresh()->getRawOriginal())->toBe($before)
        ->and($payment->fresh()->reservation?->getRawOriginal())->toBe($beforeReservation)
        ->and($payment->fresh()->reservationIntent?->getRawOriginal())->toBe($beforeIntent);
})->with([
    'foreign reservation' => ['other', null],
    'foreign intent' => [null, 'other'],
    'both foreign' => ['other', 'other'],
    'conflicting reservation' => ['other', 'owner'],
    'conflicting intent' => ['owner', 'other'],
    'no ownership links' => [null, null],
]);

it('B01 denies missing and unauthenticated refund requests without contacting the provider', function () {
    $payment = ($this->makePayment)($this->owner, null);
    $this->postJson("/api/customer/payments/{$payment->id}/refund", ['reason' => 'Test'])->assertUnauthorized();
    $this->actingAs($this->owner, 'sanctum')->postJson('/api/customer/payments/999999/refund', ['reason' => 'Test'])
        ->assertNotFound()->assertExactJson(['message' => 'Payment not found']);
    Http::assertNothingSent();
    expect($payment->fresh()->status)->toBe(PaymentTransactionStatus::PAID);
});
