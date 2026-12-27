<?php

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionStatus;
use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::preventStrayRequests();
    $this->hotel = Hotel::factory()->create();
    $this->actor = User::factory()->create(['hotel_id' => $this->hotel->id, 'role' => UserRole::RECEPTIONIST]);
    $this->room = Room::factory()->create(['hotel_id' => $this->hotel->id]);
});

it('XI-03 keeps raw financial evidence private while preserving the receptionist payment projection', function (PaymentMethod $method) {
    $reservation = Reservation::factory()->create([
        'room_id' => $this->room->id, 'total_amount' => '100.00', 'payment_status' => PaymentStatus::PAID,
    ]);
    $payment = Payment::create([
        'reservation_id' => $reservation->id,
        'amount' => '100.00', 'currency' => 'ETB', 'method' => $method,
        'status' => PaymentTransactionStatus::PAID, 'transaction_reference' => 'local-operational-reference',
        'paid_at' => now()->subMinute(), 'collected_by' => $this->actor->id,
        'meta' => [
            'chapa_verification' => ['data' => ['reference' => 'synthetic-private-provider-reference', 'email' => 'private-provider@example.test']],
            'refund_claim' => ['merchant_reference' => 'synthetic-private-refund-claim'],
            'internal_note' => 'synthetic-private-note',
            'unknown_future_field' => ['value' => 'synthetic-private-unknown'],
        ],
    ]);
    $before = $payment->fresh()->getRawOriginal();
    $reservationBefore = $reservation->fresh()->getRawOriginal();

    $response = $this->withToken($this->actor->createToken('xi03')->plainTextToken)
        ->getJson('/api/receptionist/reservations')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $reservation->id)
        ->assertJsonPath('data.0.amount_paid', 100)
        ->assertJsonPath('data.0.currency', 'ETB')
        ->assertJsonCount(1, 'data.0.payments')
        ->assertJsonPath('data.0.payments.0.id', $payment->id)
        ->assertJsonPath('data.0.payments.0.reservation_id', $reservation->id)
        ->assertJsonPath('data.0.payments.0.amount', '100.00')
        ->assertJsonPath('data.0.payments.0.currency', 'ETB')
        ->assertJsonPath('data.0.payments.0.method', $method->value)
        ->assertJsonPath('data.0.payments.0.status', PaymentTransactionStatus::PAID->value)
        ->assertJsonPath('data.0.payments.0.transaction_reference', 'local-operational-reference')
        ->assertJsonPath('data.0.payments.0.collected_by', $this->actor->id);

    expect($response->json('data.0.payments.0'))->not->toHaveKey('meta');
    foreach (['synthetic-private-provider-reference', 'private-provider@example.test', 'synthetic-private-refund-claim', 'synthetic-private-note', 'synthetic-private-unknown'] as $marker) {
        expect($response->getContent())->not->toContain($marker);
    }
    expect($payment->fresh()->getRawOriginal())->toBe($before)
        ->and($reservation->fresh()->getRawOriginal())->toBe($reservationBefore);
    Http::assertNothingSent();
})->with([PaymentMethod::CHAPA, PaymentMethod::CASH]);

it('XI-03 preserves an empty local payment collection and excludes foreign reservation payments', function () {
    $local = Reservation::factory()->create(['room_id' => $this->room->id]);
    $foreignRoom = Room::factory()->create(['hotel_id' => Hotel::factory()->create()->id]);
    $foreign = Reservation::factory()->create(['room_id' => $foreignRoom->id]);
    $payment = Payment::create([
        'reservation_id' => $foreign->id, 'amount' => '100.00', 'currency' => 'ETB',
        'method' => PaymentMethod::CASH, 'status' => PaymentTransactionStatus::PAID,
        'transaction_reference' => 'foreign-private-payment-reference',
    ]);
    $before = $payment->fresh()->getRawOriginal();
    $response = $this->actingAs($this->actor, 'sanctum')->getJson('/api/receptionist/reservations')
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $local->id)
        ->assertJsonCount(0, 'data.0.payments')->assertJsonPath('data.0.amount_paid', 0);
    expect($response->getContent())->not->toContain('foreign-private-payment-reference')
        ->and($payment->fresh()->getRawOriginal())->toBe($before);
    Http::assertNothingSent();
});
