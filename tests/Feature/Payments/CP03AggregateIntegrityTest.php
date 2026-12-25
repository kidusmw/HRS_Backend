<?php

use App\Actions\Payments\Chapa\RefundChapaPaymentAction;
use App\DTO\Payments\Chapa\RefundChapaPaymentRequestDto;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionStatus;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\User;
use App\Enums\UserRole;
use Illuminate\Support\Facades\Http;

function cp03AggregatePayment(Reservation $reservation, string $amount, string $currency, PaymentTransactionStatus $status, string $ref): Payment
{
    return Payment::create([
        'reservation_id' => $reservation->id, 'amount' => $amount, 'currency' => $currency,
        'method' => PaymentMethod::CHAPA, 'status' => $status,
        'transaction_reference' => $ref, 'paid_at' => now()->subHour(),
    ]);
}

it('T21 never adds foreign-currency captures to an ETB reservation total', function (array $payments) {
    // V1 reservation quotes are ETB; the reservation schema has no currency.
    $reservation = Reservation::factory()->create(['total_amount' => '100.00', 'payment_status' => PaymentStatus::PENDING]);
    foreach ($payments as $index => [$amount, $currency]) {
        cp03AggregatePayment($reservation, $amount, $currency, PaymentTransactionStatus::PAID, 'aggregate-'.$index);
    }
    $before = Payment::orderBy('id')->get()->map->getRawOriginal()->all();

    expect($reservation->calculatePaymentStatus())->toBe(PaymentStatus::PENDING)
        ->and($reservation->fresh()->payment_status)->toBe(PaymentStatus::PENDING)
        ->and(Payment::orderBy('id')->get()->map->getRawOriginal()->all())->toBe($before);
})->with([
    'foreign currency only' => [[['100.00', 'USD']]],
    'one minor unit short' => [[['99.99', 'ETB'], ['0.01', 'USD']]],
    'mixed currency' => [[['50.00', 'ETB'], ['50.00', 'USD']]],
]);

it('T21 preserves a fully refunded reservation on recalculation when no captured funds remain', function () {
    $reservation = Reservation::factory()->create(['total_amount' => '100.00', 'payment_status' => PaymentStatus::REFUNDED]);
    cp03AggregatePayment($reservation, '100.00', 'ETB', PaymentTransactionStatus::REFUNDED, 'aggregate-refunded');
    $before = Payment::sole()->getRawOriginal();

    expect($reservation->calculatePaymentStatus())->toBe(PaymentStatus::REFUNDED)
        ->and($reservation->fresh()->payment_status)->toBe(PaymentStatus::REFUNDED)
        ->and(Payment::sole()->getRawOriginal())->toBe($before);
});

it('T21 excludes foreign captures even when recalculating an already refunded ETB reservation', function () {
    $reservation = Reservation::factory()->create(['total_amount' => '100.00', 'payment_status' => PaymentStatus::REFUNDED]);
    cp03AggregatePayment($reservation, '100.00', 'ETB', PaymentTransactionStatus::REFUNDED, 'aggregate-etb-refunded');
    cp03AggregatePayment($reservation, '100.00', 'USD', PaymentTransactionStatus::PAID, 'aggregate-usd-captured');

    expect($reservation->calculatePaymentStatus())->toBe(PaymentStatus::REFUNDED)
        ->and($reservation->fresh()->payment_status)->toBe(PaymentStatus::REFUNDED);
});


it('T21 exposes only matching-currency captured amounts through reservation list endpoints', function () {
    $reservation = Reservation::factory()->create(['total_amount' => '100.00', 'payment_status' => PaymentStatus::PENDING]);
    cp03AggregatePayment($reservation, '100.00', 'USD', PaymentTransactionStatus::PAID, 'projection-usd');
    cp03AggregatePayment($reservation, '33.33', 'ETB', PaymentTransactionStatus::PAID, 'projection-etb-a');
    cp03AggregatePayment($reservation, '66.66', 'ETB', PaymentTransactionStatus::COMPLETED, 'projection-etb-b');
    cp03AggregatePayment($reservation, '0.01', 'ETB', PaymentTransactionStatus::REFUNDED, 'projection-refunded');
    $before = Payment::orderBy('id')->get()->map->getRawOriginal()->all();
    $this->actingAs($reservation->user, 'sanctum')->getJson('/api/customer/reservations')
        ->assertOk()->assertJsonPath('data.0.id', $reservation->id)
        ->assertJsonPath('data.0.amountPaid', 99.99)->assertJsonPath('data.0.currency', 'ETB');
    $receptionist = User::factory()->create(['hotel_id' => $reservation->room->hotel_id, 'role' => UserRole::RECEPTIONIST]);
    $this->actingAs($receptionist, 'sanctum')->getJson('/api/receptionist/reservations')
        ->assertOk()->assertJsonPath('data.0.id', $reservation->id)
        ->assertJsonPath('data.0.amount_paid', 99.99)->assertJsonPath('data.0.currency', 'ETB');
    expect(Payment::orderBy('id')->get()->map->getRawOriginal()->all())->toBe($before)
        ->and($reservation->fresh()->payment_status)->toBe(PaymentStatus::PENDING);
});

it('T21 recomputes the aggregate after a real refund HTTP response instead of marking all money refunded', function () {
    config(['services.chapa.base_url' => 'https://gateway.example.test/v1', 'services.chapa.secret_key' => 'fake-aggregate-key']);
    Http::preventStrayRequests();
    $reservation = Reservation::factory()->create(['total_amount' => '100.00', 'payment_status' => PaymentStatus::PAID]);
    $a = cp03AggregatePayment($reservation, '60.00', 'ETB', PaymentTransactionStatus::PAID, 'aggregate-a');
    $b = cp03AggregatePayment($reservation, '40.00', 'ETB', PaymentTransactionStatus::PAID, 'aggregate-b');
    $foreign = cp03AggregatePayment($reservation, '100.00', 'USD', PaymentTransactionStatus::PAID, 'aggregate-foreign');
    foreach ([$a, $b] as $payment) {
        $payment->update(['meta' => ['chapa_verification' => ['data' => [
            'tx_ref' => $payment->transaction_reference, 'reference' => 'provider-'.$payment->transaction_reference,
            'status' => 'success', 'amount' => $payment->amount, 'currency' => 'ETB',
        ]]]]);
    }
    Http::fake([
        'https://gateway.example.test/v1/refund/provider-aggregate-a' => Http::response(['status' => 'success', 'data' => ['ref_id' => 'refund-a']]),
        'https://gateway.example.test/v1/refund/provider-aggregate-b' => Http::response(['status' => 'success', 'data' => ['ref_id' => 'refund-b']]),
        'https://gateway.example.test/v1/refund/refund-a/verify' => fn () => Http::response(['status' => 'success', 'data' => [
            'ref_id' => 'refund-a', 'payment_reference' => 'provider-aggregate-a', 'merchant_reference' => $a->fresh()->meta['refund_claim']['merchant_reference'],
            'amount' => '60.00', 'currency' => 'ETB', 'status' => 'refunded',
        ]]),
        'https://gateway.example.test/v1/refund/refund-b/verify' => fn () => Http::response(['status' => 'success', 'data' => [
            'ref_id' => 'refund-b', 'payment_reference' => 'provider-aggregate-b', 'merchant_reference' => $b->fresh()->meta['refund_claim']['merchant_reference'],
            'amount' => '40.00', 'currency' => 'ETB', 'status' => 'refunded',
        ]]),
    ]);
    $before = $foreign->getRawOriginal();
    $this->actingAs($reservation->user, 'sanctum')->postJson("/api/customer/payments/{$a->id}/refund", ['reason' => 'Test'])->assertOk();
    expect($a->fresh()->status)->toBe(PaymentTransactionStatus::REFUNDED)
        ->and($b->fresh()->status)->toBe(PaymentTransactionStatus::PAID)
        ->and($reservation->fresh()->payment_status)->toBe(PaymentStatus::PENDING)
        ->and($reservation->fresh()->capturedMinorUnits())->toBe(4000);
    $this->postJson("/api/customer/payments/{$b->id}/refund", ['reason' => 'Test'])->assertOk();
    expect($b->fresh()->status)->toBe(PaymentTransactionStatus::REFUNDED)
        ->and($reservation->fresh()->payment_status)->toBe(PaymentStatus::REFUNDED)
        ->and($reservation->fresh()->calculatePaymentStatus())->toBe(PaymentStatus::REFUNDED)
        ->and($foreign->fresh()->getRawOriginal())->toBe($before);
    Http::assertSentCount(4);
});
