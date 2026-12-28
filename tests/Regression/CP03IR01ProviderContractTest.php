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
        'services.chapa.secret_key' => 'fake-ir01-provider-key',
        'services.chapa.webhook_secret' => 'fake-ir01-webhook-secret',
        'services.chapa.mode' => 'test',
    ]);
    Http::preventStrayRequests();

    $this->hotel = Hotel::factory()->create();
    $this->owner = User::factory()->create(['name' => 'Synthetic Customer', 'phone_number' => '+251911000041']);
    $this->room = Room::factory()->create([
        'hotel_id' => $this->hotel->id, 'type' => 'Standard',
        'price' => 100, 'status' => RoomStatus::AVAILABLE,
    ]);
    $this->makePayment = function () {
        $intent = ReservationIntent::create([
            'hotel_id' => $this->hotel->id, 'user_id' => $this->owner->id,
            'room_type' => 'Standard', 'check_in' => '2026-01-11', 'check_out' => '2026-01-13',
            'nights' => 2, 'total_amount' => 200, 'currency' => 'ETB',
            'status' => 'pending', 'expires_at' => now()->addDay(),
        ]);
        $payment = Payment::create([
            'reservation_intent_id' => $intent->id, 'amount' => 200, 'currency' => 'ETB',
            'method' => PaymentMethod::CHAPA, 'status' => PaymentTransactionStatus::INITIATED,
            'transaction_reference' => 'ir01-provider-ref', 'meta' => ['original' => 'preserve'],
        ]);

        return [$intent, $payment];
    };
    $this->providerBody = [
        'message' => 'Payment details', 'status' => 'success',
        'data' => [
            'tx_ref' => 'ir01-provider-ref', 'reference' => 'synthetic-provider-reference',
            'amount' => '200.00', 'currency' => 'ETB', 'status' => 'success', 'mode' => 'test',
        ],
    ];
});

function ir01ProviderWebhook($test)
{
    $body = json_encode(['tx_ref' => 'ir01-provider-ref'], JSON_THROW_ON_ERROR);

    return $test->call('POST', '/api/webhooks/chapa', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_CHAPA_SIGNATURE' => hash_hmac('sha256', $body, 'fake-ir01-webhook-secret'),
    ], $body);
}

it('FI-01 rejects insufficient capture evidence without mutating payment or intent', function (string $path, string $defect) {
    [$intent, $payment] = ($this->makePayment)();
    $beforePayment = $payment->fresh()->getRawOriginal();
    $beforeIntent = $intent->fresh()->getRawOriginal();
    $body = $this->providerBody;
    switch ($defect) {
        case 'missing envelope status':
            unset($body['status']);
            break;
        case 'failed envelope':
            $body['status'] = 'failed';
            break;
        case 'pending envelope':
            $body['status'] = 'pending';
            break;
        case 'missing mode':
            unset($body['data']['mode']);
            break;
        case 'wrong mode':
            $body['data']['mode'] = 'live';
            break;
        case 'unconfigured mode':
            config(['services.chapa.mode' => null]);
            break;
    }
    Http::fake(['https://gateway.example.test/v1/transaction/verify/ir01-provider-ref' => Http::response($body)]);

    if ($path === 'verify') {
        $this->getJson('/api/payments/chapa/verify?tx_ref=ir01-provider-ref');
    } else {
        ir01ProviderWebhook($this);
    }

    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => $request->method() === 'GET'
        && $request->url() === 'https://gateway.example.test/v1/transaction/verify/ir01-provider-ref');
    expect($payment->fresh()->getRawOriginal())->toBe($beforePayment)
        ->and($intent->fresh()->getRawOriginal())->toBe($beforeIntent);
    $this->assertDatabaseCount('reservations', 0);
    $this->assertDatabaseCount('payments', 1);
})->with(['verify', 'webhook'])->with([
    'missing envelope status', 'failed envelope', 'pending envelope',
    'missing mode', 'wrong mode', 'unconfigured mode',
]);

it('FI-01 accepts matching test or live capture evidence without treating verification alone as fulfillment', function (string $mode) {
    config(['services.chapa.mode' => $mode]);
    [$intent, $payment] = ($this->makePayment)();
    $body = $this->providerBody;
    $body['data']['mode'] = $mode;
    Http::fake(['https://gateway.example.test/v1/transaction/verify/ir01-provider-ref' => Http::response($body)]);

    $this->getJson('/api/payments/chapa/verify?tx_ref=ir01-provider-ref')->assertOk();
    Http::assertSentCount(1);
    expect($payment->fresh()->status)->toBe(PaymentTransactionStatus::PAID)
        ->and($payment->fresh()->paid_at)->not->toBeNull()
        ->and($payment->fresh()->meta['chapa_verification'])->toBe($body)
        ->and($payment->fresh()->reservation_id)->toBeNull()
        ->and($intent->fresh()->status)->toBe('pending');
    $this->assertDatabaseCount('reservations', 0);
})->with(['test', 'live']);

it('FI-01 accepts a signed webhook with complete matching evidence and fulfills exactly once', function () {
    [$intent, $payment] = ($this->makePayment)();
    Http::fake(['https://gateway.example.test/v1/transaction/verify/ir01-provider-ref' => Http::response($this->providerBody)]);
    ir01ProviderWebhook($this)->assertOk();
    ir01ProviderWebhook($this)->assertOk();
    Http::assertSentCount(1);
    $reservation = Reservation::sole();
    expect($payment->fresh()->status)->toBe(PaymentTransactionStatus::PAID)
        ->and($payment->fresh()->reservation_id)->toBe($reservation->id)
        ->and($payment->fresh()->meta['chapa_verification'])->toBe($this->providerBody)
        ->and($reservation->payment_status)->toBe(PaymentStatus::PAID)
        ->and($intent->fresh()->status)->toBe('confirmed');
    $this->assertDatabaseCount('payments', 1);
});

it('FI-02 initializes checkout with the GET verification callback rather than the signed POST webhook', function () {
    Http::fake(['https://gateway.example.test/v1/transaction/initialize' => Http::response([
        'status' => 'success', 'data' => ['checkout_url' => 'https://checkout.example.test/pay'],
    ])]);

    $response = $this->actingAs($this->owner, 'sanctum')->postJson('/api/customer/reservation-intents', [
        'hotel_id' => $this->hotel->id, 'room_type' => 'Standard',
        'check_in' => '2026-01-11', 'check_out' => '2026-01-13', 'guests' => 1,
        'return_url' => 'https://app.example.test/return',
    ])->assertCreated();
    $reference = $response->json('data.tx_ref');
    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => $request->method() === 'POST'
        && $request['tx_ref'] === $reference
        && $request['callback_url'] === route('api.payments.chapa.callback')
        && $request['callback_url'] !== route('api.webhooks.chapa'));
    expect(Payment::sole()->transaction_reference)->toBe($reference);
});

it('FI-02 handles documented GET callback fields by independently verifying the merchant reference', function (string $encoding) {
    [$intent, $payment] = ($this->makePayment)();
    Http::fake(['https://gateway.example.test/v1/transaction/verify/ir01-provider-ref' => Http::response($this->providerBody)]);
    // Neither callback status nor provider ref_id is authoritative capture evidence.
    $fields = ['trx_ref' => 'ir01-provider-ref', 'ref_id' => 'untrusted-ref', 'status' => 'failed'];
    if ($encoding === 'query') {
        $response = $this->getJson('/api/payments/chapa/verify?'.http_build_query($fields));
    } else {
        $response = $this->call('GET', '/api/payments/chapa/verify', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], json_encode($fields, JSON_THROW_ON_ERROR));
    }
    $response->assertOk()->assertJsonPath('data.tx_ref', 'ir01-provider-ref');
    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => $request->method() === 'GET'
        && $request->url() === 'https://gateway.example.test/v1/transaction/verify/ir01-provider-ref');
    expect($payment->fresh()->status)->toBe(PaymentTransactionStatus::PAID)
        ->and($intent->fresh()->status)->toBe('pending');
    $this->assertDatabaseCount('reservations', 0);
})->with(['query', 'json']);

it('FI-02 rejects conflicting callback reference aliases before provider I/O', function () {
    [$intent, $payment] = ($this->makePayment)();
    $before = $payment->fresh()->getRawOriginal();
    Http::fake(['https://gateway.example.test/v1/transaction/verify/ir01-provider-ref' => Http::response($this->providerBody)]);
    $this->getJson('/api/payments/chapa/verify?tx_ref=ir01-provider-ref&trx_ref=another-reference')->assertUnprocessable();
    Http::assertNothingSent();
    expect($payment->fresh()->getRawOriginal())->toBe($before)
        ->and($intent->fresh()->status)->toBe('pending');
});
