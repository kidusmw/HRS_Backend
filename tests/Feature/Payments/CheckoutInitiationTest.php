<?php

use App\Actions\Payments\Chapa\InitiatePaymentForIntentAction;
use App\DTO\Payments\Chapa\CreatePaymentForIntentDto;
use App\Enums\PaymentMethod;
use App\Enums\PaymentTransactionStatus;
use App\Enums\RoomStatus;
use App\Exceptions\Payments\ChapaRequestFailedException;
use App\Models\Hotel;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\ReservationIntent;
use App\Models\Room;
use App\Models\User;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 1, 10)->startOfDay());
    config(['services.chapa.base_url' => 'https://gateway.example.test/v1', 'services.chapa.secret_key' => 'fake-init-key']);
    Http::preventStrayRequests();
    $this->hotel = Hotel::factory()->create();
    $this->owner = User::factory()->create(['name' => 'Synthetic Customer', 'phone_number' => '+251911000041']);
    $this->room = Room::factory()->create(['hotel_id' => $this->hotel->id, 'type' => 'Standard', 'price' => 125.50, 'status' => RoomStatus::AVAILABLE]);
    $this->payload = ['hotel_id' => $this->hotel->id, 'room_type' => 'Standard',
        'check_in' => '2026-01-11', 'check_out' => '2026-01-14', 'guests' => 1,
        'return_url' => 'https://app.example.test/return?source=checkout&tx_ref=old#receipt'];
    $this->makeIntent = fn (string $status = 'pending') => ReservationIntent::create([
        'user_id' => $this->owner->id, 'hotel_id' => $this->hotel->id, 'room_type' => 'Standard',
        'check_in' => '2026-01-11', 'check_out' => '2026-01-14', 'nights' => 3,
        'total_amount' => 376.50, 'currency' => 'ETB', 'status' => $status, 'expires_at' => now()->addDay(),
    ]);
});

it('creates an owned intent and correlated payment through the checkout API', function () {
    Http::fake(['https://gateway.example.test/v1/transaction/initialize' => Http::response([
        'data' => ['checkout_url' => 'https://checkout.example.test/pay', 'status' => 'pending'],
    ])]);
    $response = $this->actingAs($this->owner, 'sanctum')->postJson('/api/customer/reservation-intents', $this->payload)
        ->assertCreated()->assertJsonPath('data.checkout_url', 'https://checkout.example.test/pay');
    $intent = ReservationIntent::sole();
    $payment = Payment::sole();
    $ref = $response->json('data.tx_ref');
    expect($ref)->toBeString()->not->toBeEmpty();
    $response->assertJsonPath('data.intent_id', $intent->id);
    expect($intent->user_id)->toBe($this->owner->id)
        ->and($intent->hotel_id)->toBe($this->hotel->id)
        ->and($intent->total_amount)->toBe('376.50')
        ->and($intent->status)->toBe('pending')
        ->and($payment->reservation_intent_id)->toBe($intent->id)
        ->and($payment->reservation_id)->toBeNull()
        ->and($payment->transaction_reference)->toBe($ref)
        ->and((float) $payment->amount)->toBe(376.5)
        ->and($payment->currency)->toBe('ETB')
        ->and($payment->method)->toBe(PaymentMethod::CHAPA)
        ->and($payment->status)->toBe(PaymentTransactionStatus::INITIATED)
        ->and($payment->meta['chapa_init_response']['checkout_url'])->toBe('https://checkout.example.test/pay');
    $this->assertDatabaseCount('reservations', 0);
    Http::assertSentCount(1);
    Http::assertSent(function ($request) use ($ref) {
        $url = parse_url($request['return_url']);
        parse_str($url['query'], $params);
        return $request->method() === 'POST' && $request['tx_ref'] === $ref
            && (float) $request['amount'] === 376.5 && $request['currency'] === 'ETB'
            && $request['email'] === $this->owner->email && $request['first_name'] === 'Synthetic'
            && $request['last_name'] === 'Customer' && $request['phone_number'] === $this->owner->phone_number
            && $request['callback_url'] === route('api.webhooks.chapa')
            && $params === ['source' => 'checkout', 'tx_ref' => $ref]
            && $url['host'] === 'app.example.test' && $url['fragment'] === 'receipt';
    });
});

it('rejects an unavailable room without initiating payment', function () {
    $this->room->update(['status' => RoomStatus::MAINTENANCE]);
    Http::fake();
    $this->actingAs($this->owner, 'sanctum')->postJson('/api/customer/reservation-intents', $this->payload)->assertStatus(500);
    $this->assertDatabaseCount('reservation_intents', 0);
    $this->assertDatabaseCount('payments', 0);
    Http::assertNothingSent();
});

it('rejects unauthenticated checkout without any side effects', function () {
    Http::fake();
    $this->postJson('/api/customer/reservation-intents', $this->payload)->assertUnauthorized();
    $this->assertDatabaseCount('reservation_intents', 0);
    $this->assertDatabaseCount('payments', 0);
    Http::assertNothingSent();
});

it('rejects initiation for a nonpending intent before contacting the gateway', function () {
    $intent = ($this->makeIntent)('confirmed');
    Http::fake();
    $dto = new CreatePaymentForIntentDto($intent->id, 'nonpending-ref', 376.50, 'ETB', 'https://app.example.test/webhook', 'https://app.example.test/return');
    expect(fn () => app(InitiatePaymentForIntentAction::class)->execute($dto))->toThrow(Exception::class, 'Reservation intent is not pending');
    $this->assertDatabaseCount('payments', 0);
    Http::assertNothingSent();
});

it('does not mark a payment successful when initialization is rejected', function () {
    $intent = ($this->makeIntent)();
    Http::fake(['https://gateway.example.test/v1/transaction/initialize' => Http::response(['message' => 'Synthetic rejection'], 422)]);
    $dto = new CreatePaymentForIntentDto($intent->id, 'rejected-ref', 376.50, 'ETB', 'https://app.example.test/webhook', 'https://app.example.test/return');
    expect(fn () => app(InitiatePaymentForIntentAction::class)->execute($dto))->toThrow(ChapaRequestFailedException::class);
    Http::assertSentCount(1);
    expect($intent->fresh()->status)->toBe('pending');
    $this->assertDatabaseCount('reservations', 0);
    expect(Payment::whereIn('status', ['paid', 'completed'])->count())->toBe(0);
    // No assertion that losing the correlation record is desirable: T04 remains open.
});
