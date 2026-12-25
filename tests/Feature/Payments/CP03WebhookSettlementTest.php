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
        'services.chapa.secret_key' => 'fake-cp03-webhook-key',
        'services.chapa.webhook_secret' => 'fake-cp03-webhook-secret',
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
    $this->payment = Payment::create([
        'reservation_intent_id' => $this->intent->id,
        'amount' => 200,
        'currency' => 'ETB',
        'method' => PaymentMethod::CHAPA,
        'status' => PaymentTransactionStatus::INITIATED,
        'transaction_reference' => 'cp03-webhook',
        'meta' => ['original' => 'preserve'],
    ]);
});

function cp03SignedWebhook($test)
{
    $body = json_encode(['tx_ref' => 'cp03-webhook'], JSON_THROW_ON_ERROR);

    return $test->call('POST', '/api/webhooks/chapa', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_CHAPA_SIGNATURE' => hash_hmac('sha256', $body, 'fake-cp03-webhook-secret'),
    ], $body);
}

it('T20 never fulfills a signed webhook when provider or stored payment money and identity disagree', function (string $ref, string $amount, string $storedAmount, string $storedCurrency) {
    $this->payment->update(['amount' => $storedAmount, 'currency' => $storedCurrency]);
    Http::fake(['https://gateway.example.test/v1/transaction/verify/cp03-webhook' => Http::response([
        'status' => 'success',
        'data' => [
            'status' => 'success',
            'tx_ref' => $ref,
            'amount' => $amount,
            'currency' => 'ETB',
        ],
    ])]);

    $response = cp03SignedWebhook($this);
    Http::assertSentCount(1);

    expect($response->status())->toBeLessThan(500)
        ->and($this->payment->fresh()->status)->not->toBeIn([
            PaymentTransactionStatus::PAID,
            PaymentTransactionStatus::COMPLETED,
        ])
        ->and($this->payment->fresh()->paid_at)->toBeNull()
        ->and($this->payment->fresh()->reservation_id)->toBeNull()
        ->and($this->payment->fresh()->meta['original'])->toBe('preserve')
        ->and($this->intent->fresh()->status)->not->toBe('confirmed');
    $this->assertDatabaseCount('reservations', 0);
    $this->assertDatabaseCount('payments', 1);
})->with([
    'wrong provider reference' => ['another-reference', '200.00', '200.00', 'ETB'],
    'underpaid by one minor unit' => ['cp03-webhook', '199.99', '200.00', 'ETB'],
    'stored payment amount differs from intent' => ['cp03-webhook', '200.00', '201.00', 'ETB'],
    'stored payment currency differs from intent' => ['cp03-webhook', '200.00', '200.00', 'USD'],
]);

it('B06 processes a signed pending observation followed by a valid success without losing the intent', function () {
    Http::fake(['https://gateway.example.test/v1/transaction/verify/cp03-webhook' => Http::sequence()
        ->push(['data' => ['tx_ref' => 'cp03-webhook', 'status' => 'pending', 'amount' => '200.00', 'currency' => 'ETB']])
        ->push(['data' => ['tx_ref' => 'cp03-webhook', 'status' => 'success', 'amount' => '200.00', 'currency' => 'ETB']])]);

    cp03SignedWebhook($this)->assertOk();
    expect($this->payment->fresh()->status)->toBe(PaymentTransactionStatus::PENDING)
        ->and($this->intent->fresh()->status)->toBe('pending');
    $this->assertDatabaseCount('reservations', 0);

    cp03SignedWebhook($this)->assertOk();
    Http::assertSentCount(2);
    $reservation = Reservation::sole();
    expect($this->payment->fresh()->status)->toBe(PaymentTransactionStatus::PAID)
        ->and($this->payment->fresh()->reservation_id)->toBe($reservation->id)
        ->and($this->intent->fresh()->status)->toBe('confirmed')
        ->and($reservation->room_id)->toBe($this->room->id)
        ->and($reservation->user_id)->toBe($this->intent->user_id)
        ->and($reservation->total_amount)->toBe('200.00')
        ->and($reservation->payment_status)->toBe(PaymentStatus::PAID);
    $this->assertDatabaseCount('payments', 1);
});

it('T05 preserves a competing captured settlement when a stale webhook returns after provider verification', function (string $status, string $amount) {
    $paidAt = now()->subMinute();
    // Inject a competing committed-state observation during provider I/O.
    // This is a sequential interleaving oracle, not a physical concurrency test.
    Http::fake(['https://gateway.example.test/v1/transaction/verify/cp03-webhook' => function () use ($paidAt, $status, $amount) {
        $reservation = Reservation::factory()->create([
            'room_id' => $this->room->id,
            'user_id' => $this->intent->user_id,
            'check_in' => $this->intent->check_in,
            'check_out' => $this->intent->check_out,
            'status' => 'confirmed',
            'total_amount' => 200,
            'payment_status' => PaymentStatus::PAID,
        ]);
        $this->intent->update(['status' => 'confirmed']);
        $this->payment->update([
            'status' => PaymentTransactionStatus::PAID,
            'paid_at' => $paidAt,
            'reservation_id' => $reservation->id,
            'meta' => ['original' => 'preserve', 'capture_evidence' => 'winner'],
        ]);

        return Http::response(['data' => [
            'tx_ref' => 'cp03-webhook',
            'status' => $status,
            'amount' => $amount,
            'currency' => 'ETB',
        ]]);
    }]);

    $response = cp03SignedWebhook($this);
    Http::assertSentCount(1);
    $payment = $this->payment->fresh();
    $reservation = Reservation::sole();
    expect($response->status())->toBeLessThan(500)
        ->and($payment->status)->toBe(PaymentTransactionStatus::PAID)
        ->and($payment->paid_at->eq($paidAt))->toBeTrue()
        ->and($payment->reservation_id)->toBe($reservation->id)
        ->and($payment->meta['capture_evidence'])->toBe('winner')
        ->and($this->intent->fresh()->status)->toBe('confirmed')
        ->and($reservation->payment_status)->toBe(PaymentStatus::PAID);
    $this->assertDatabaseCount('payments', 1);
})->with([
    'stale failure' => ['failed', '200.00'],
    'stale pending' => ['pending', '200.00'],
    'stale amount mismatch' => ['success', '199.00'],
]);
