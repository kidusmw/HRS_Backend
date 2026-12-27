<?php

use App\Enums\PaymentMethod;
use App\Enums\PaymentTransactionStatus;
use App\Enums\RoomStatus;
use App\Models\Hotel;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\ReservationIntent;
use App\Models\Room;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 1, 10)->startOfDay());
    config([
        'services.chapa.base_url' => 'https://gateway.example.test/v1',
        'services.chapa.secret_key' => 'fake-expiry-key',
        'services.chapa.webhook_secret' => 'fake-expiry-secret',
    ]);
    Http::preventStrayRequests();
    $hotel = Hotel::factory()->create();
    $this->room = Room::factory()->create([
        'hotel_id' => $hotel->id, 'type' => 'Standard',
        'price' => 100, 'status' => RoomStatus::AVAILABLE,
    ]);
    $this->intent = ReservationIntent::create([
        'hotel_id' => $hotel->id, 'user_id' => User::factory()->create()->id,
        'room_type' => 'Standard', 'check_in' => '2026-01-11', 'check_out' => '2026-01-13',
        'nights' => 2, 'total_amount' => 200, 'currency' => 'ETB',
        'status' => 'pending', 'expires_at' => now()->addMinute(),
    ]);
    $this->payment = Payment::create([
        'reservation_intent_id' => $this->intent->id, 'amount' => 200, 'currency' => 'ETB',
        'method' => PaymentMethod::CHAPA, 'status' => PaymentTransactionStatus::INITIATED,
        'transaction_reference' => 'late-capture', 'meta' => ['original' => 'preserve'],
    ]);
    Http::fake(['https://gateway.example.test/v1/transaction/verify/late-capture' => Http::response([
        'status' => 'success', 'data' => [
            'tx_ref' => 'late-capture', 'status' => 'success', 'amount' => '200.00',
            'currency' => 'ETB', 'reference' => 'provider-late-capture',
        ],
    ])]);
});

function cp03ExpiryWebhook($test)
{
    $body = json_encode(['tx_ref' => 'late-capture'], JSON_THROW_ON_ERROR);

    return $test->call('POST', '/api/webhooks/chapa', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        'HTTP_CHAPA_SIGNATURE' => hash_hmac('sha256', $body, 'fake-expiry-secret'),
    ], $body);
}

function cp03AssertExpiredCapture($test): void
{
    $payment = $test->payment->fresh();
    expect($payment->status)->toBe(PaymentTransactionStatus::PAID)
        ->and($payment->paid_at)->not->toBeNull()
        ->and($payment->reservation_id)->toBeNull()
        ->and($payment->meta['fulfillment_state'])->toBe('reconciliation_required')
        ->and($payment->meta['original'])->toBe('preserve')
        ->and($payment->meta['chapa_verification']['data']['reference'])->toBe('provider-late-capture')
        ->and($test->intent->fresh()->status)->not->toBe('confirmed');
    expect(Payment::count())->toBe(1)
        ->and(Reservation::count())->toBe(0);
}

it('T19 records late provider success without fulfilling an expired intent', function (int $seconds, string $delivery) {
    $this->travel($seconds)->seconds();
    if ($delivery === 'verify') {
        $this->getJson('/api/payments/chapa/verify?tx_ref=late-capture')->assertOk();
    } else {
        cp03ExpiryWebhook($this)->assertOk();
    }
    Http::assertSentCount(1);
    cp03AssertExpiredCapture($this);
    $paidAt = $this->payment->fresh()->paid_at;

    cp03ExpiryWebhook($this)->assertOk();
    Http::assertSentCount(1);
    cp03AssertExpiredCapture($this);
    expect($this->payment->fresh()->paid_at->eq($paidAt))->toBeTrue();
})->with([
    'webhook at boundary' => [60, 'webhook'],
    'webhook after boundary' => [61, 'webhook'],
    'public verification at boundary' => [60, 'verify'],
    'public verification after boundary' => [61, 'verify'],
]);

it('T19 rechecks expiry before recovering an earlier capture', function () {
    $this->getJson('/api/payments/chapa/verify?tx_ref=late-capture')->assertOk();
    expect($this->payment->fresh()->status)->toBe(PaymentTransactionStatus::PAID)
        ->and($this->payment->fresh()->meta['fulfillment_state'])->toBe('pending');
    $paidAt = $this->payment->fresh()->paid_at;
    $this->assertDatabaseCount('reservations', 0);

    $this->travel(60)->seconds();
    cp03ExpiryWebhook($this)->assertOk();
    Http::assertSentCount(1);
    cp03AssertExpiredCapture($this);
    expect($this->payment->fresh()->paid_at->eq($paidAt))->toBeTrue();
});

it('T19 preserves a capture with an unknown historical deadline for reconciliation', function () {
    $this->intent->update(['expires_at' => null]);
    cp03ExpiryWebhook($this)->assertOk();
    Http::assertSentCount(1);
    cp03AssertExpiredCapture($this);
    expect($this->payment->fresh()->meta['reconciliation_reason'])->toBe('intent_deadline_unavailable_or_passed');
});

it('T19 rechecks the deadline after inventory selection crosses the boundary', function () {
    $this->getJson('/api/payments/chapa/verify?tx_ref=late-capture')->assertOk();
    expect($this->payment->fresh()->meta['fulfillment_state'])->toBe('pending');
    // Simulate time passing while the allocator queries inventory. This is
    // a deterministic clock interleaving, not a physical lock-wait test.
    DB::listen(function ($query) {
        $sql = strtolower($query->sql);
        if (str_contains($sql, 'select exists') && str_contains($sql, 'reservations')
            && str_contains($sql, 'room_id') && str_contains($sql, 'check_in') && str_contains($sql, 'check_out')) {
            $this->travelTo($this->intent->expires_at);
        }
    });

    cp03ExpiryWebhook($this)->assertOk();
    Http::assertSentCount(1);
    cp03AssertExpiredCapture($this);
    expect($this->payment->fresh()->meta['reconciliation_reason'])->toBe('intent_deadline_unavailable_or_passed');
});
