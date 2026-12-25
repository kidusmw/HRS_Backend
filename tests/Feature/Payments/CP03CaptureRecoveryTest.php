<?php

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
    $this->travelTo(now()->setDate(2026, 1, 10)->startOfDay());
    config([
        'services.chapa.base_url' => 'https://gateway.example.test/v1',
        'services.chapa.secret_key' => 'fake-cp03-capture-key',
        'services.chapa.webhook_secret' => 'fake-cp03-capture-secret',
    ]);
    Http::preventStrayRequests();

    $hotel = Hotel::factory()->create();
    $this->room = Room::factory()->create([
        'hotel_id' => $hotel->id,
        'type' => 'Standard',
        'price' => 100,
        'status' => RoomStatus::AVAILABLE,
    ]);
    $this->intent = ReservationIntent::create([
        'hotel_id' => $hotel->id,
        'user_id' => User::factory()->create()->id,
        'room_type' => 'Standard',
        'check_in' => '2026-01-11',
        'check_out' => '2026-01-13',
        'nights' => 2,
        'total_amount' => 200,
        'currency' => 'ETB',
        'status' => 'pending',
        'expires_at' => now()->addDay(),
    ]);
    $this->payment = cp03CapturePayment($this->intent, 'capture-first');
});

function cp03CapturePayment(ReservationIntent $intent, string $reference): Payment
{
    return Payment::create([
        'reservation_intent_id' => $intent->id,
        'amount' => 200,
        'currency' => 'ETB',
        'method' => PaymentMethod::CHAPA,
        'status' => PaymentTransactionStatus::INITIATED,
        'transaction_reference' => $reference,
        'meta' => ['original' => 'preserve'],
    ]);
}

function cp03CaptureResponse(string $reference): array
{
    return ['status' => 'success', 'data' => [
        'tx_ref' => $reference,
        'status' => 'success',
        'amount' => '200.00',
        'currency' => 'ETB',
        'reference' => 'provider-'.$reference,
    ]];
}

function cp03CaptureWebhook($test, string $reference = 'capture-first')
{
    $body = json_encode(['tx_ref' => $reference], JSON_THROW_ON_ERROR);

    return $test->call('POST', '/api/webhooks/chapa', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_CHAPA_SIGNATURE' => hash_hmac('sha256', $body, 'fake-cp03-capture-secret'),
    ], $body);
}

function cp03AssertUnfulfilledCapture(Payment $payment): void
{
    $payment->refresh();
    expect($payment->status)->toBeIn([PaymentTransactionStatus::PAID, PaymentTransactionStatus::COMPLETED])
        ->and($payment->paid_at)->not->toBeNull()
        ->and($payment->reservation_id)->toBeNull()
        ->and($payment->meta['original'])->toBe('preserve')
        ->and($payment->meta['chapa_verification']['data']['tx_ref'])->toBe($payment->transaction_reference)
        ->and($payment->meta['chapa_verification']['data']['reference'])->toBe('provider-'.$payment->transaction_reference);
}

it('B07 preserves capture without inventory and resumes fulfillment on signed replay without provider I/O', function () {
    $this->room->update(['status' => RoomStatus::MAINTENANCE]);
    Http::fake(['https://gateway.example.test/v1/transaction/verify/capture-first' => Http::sequence()
        ->push(cp03CaptureResponse('capture-first'))
        ->push(['message' => 'Provider unavailable'], 503)]);

    cp03CaptureWebhook($this);
    Http::assertSentCount(1);
    cp03AssertUnfulfilledCapture($this->payment);
    $this->assertDatabaseCount('reservations', 0);
    expect($this->intent->fresh()->status)->not->toBe('confirmed');
    $paidAt = $this->payment->fresh()->paid_at;

    $this->travel(5)->minutes();
    $this->room->update(['status' => RoomStatus::AVAILABLE]);
    cp03CaptureWebhook($this)->assertOk();
    cp03CaptureWebhook($this)->assertOk();
    Http::assertSentCount(1);
    $reservation = Reservation::sole();
    expect($this->payment->fresh()->reservation_id)->toBe($reservation->id)
        ->and($this->payment->fresh()->paid_at->eq($paidAt))->toBeTrue()
        ->and($this->intent->fresh()->status)->toBe('confirmed')
        ->and($reservation->room_id)->toBe($this->room->id)
        ->and($reservation->payment_status)->toBe(PaymentStatus::PAID);
    $this->assertDatabaseCount('payments', 1);
});

it('B07 preserves capture when reservation persistence throws and retries only fulfillment', function () {
    $failInsert = true;
    Reservation::creating(function () use (&$failInsert) {
        if ($failInsert) {
            throw new RuntimeException('Synthetic reservation insert failure');
        }
    });
    Http::fake(['https://gateway.example.test/v1/transaction/verify/capture-first' => Http::sequence()
        ->push(cp03CaptureResponse('capture-first'))
        ->push(['message' => 'Provider unavailable'], 503)]);

    cp03CaptureWebhook($this);
    Http::assertSentCount(1);
    cp03AssertUnfulfilledCapture($this->payment);
    $this->assertDatabaseCount('reservations', 0);
    expect($this->intent->fresh()->status)->not->toBe('confirmed');
    $paidAt = $this->payment->fresh()->paid_at;

    $failInsert = false;
    $this->travel(5)->minutes();
    cp03CaptureWebhook($this)->assertOk();
    Http::assertSentCount(1);
    $reservation = Reservation::sole();
    expect($this->payment->fresh()->reservation_id)->toBe($reservation->id)
        ->and($this->payment->fresh()->paid_at->eq($paidAt))->toBeTrue()
        ->and($this->intent->fresh()->status)->toBe('confirmed');
    $this->assertDatabaseCount('payments', 1);
});

it('T02 B07 records an intent-only capture from public verification before webhook fulfillment', function () {
    Http::fake(['https://gateway.example.test/v1/transaction/verify/capture-first' => Http::sequence()
        ->push(cp03CaptureResponse('capture-first'))
        ->push(['message' => 'Provider unavailable'], 503)]);

    $this->getJson('/api/payments/chapa/verify?tx_ref=capture-first')->assertOk();
    Http::assertSentCount(1);
    cp03AssertUnfulfilledCapture($this->payment);
    $this->assertDatabaseCount('reservations', 0);
    $paidAt = $this->payment->fresh()->paid_at;

    $this->travel(5)->minutes();
    cp03CaptureWebhook($this)->assertOk();
    cp03CaptureWebhook($this)->assertOk();
    Http::assertSentCount(1);
    $reservation = Reservation::sole();
    expect($this->payment->fresh()->reservation_id)->toBe($reservation->id)
        ->and($this->payment->fresh()->paid_at->eq($paidAt))->toBeTrue()
        ->and($this->intent->fresh()->status)->toBe('confirmed')
        ->and($reservation->total_amount)->toBe('200.00');
    $this->assertDatabaseCount('payments', 1);
});

it('B07 records a second distinct external capture for a confirmed intent without duplicating fulfillment', function () {
    $second = cp03CapturePayment($this->intent, 'capture-second');
    Http::fake([
        'https://gateway.example.test/v1/transaction/verify/capture-first' => Http::response(cp03CaptureResponse('capture-first')),
        'https://gateway.example.test/v1/transaction/verify/capture-second' => Http::response(cp03CaptureResponse('capture-second')),
    ]);

    cp03CaptureWebhook($this)->assertOk();
    $reservation = Reservation::sole();
    $firstPaidAt = $this->payment->fresh()->paid_at;
    cp03CaptureWebhook($this, 'capture-second')->assertOk();
    Http::assertSentCount(2);
    cp03AssertUnfulfilledCapture($second);
    expect($this->payment->fresh()->reservation_id)->toBe($reservation->id)
        ->and($this->payment->fresh()->paid_at->eq($firstPaidAt))->toBeTrue()
        ->and($this->intent->fresh()->status)->toBe('confirmed')
        ->and($reservation->fresh()->payment_status)->toBe(PaymentStatus::PAID)
        ->and($reservation->fresh()->total_amount)->toBe('200.00');
    $this->assertDatabaseCount('reservations', 1);
    $this->assertDatabaseCount('payments', 2);
    expect(Payment::where('reservation_id', $reservation->id)->count())->toBe(1);
});
