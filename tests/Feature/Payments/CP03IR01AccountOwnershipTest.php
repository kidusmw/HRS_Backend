<?php

use App\Enums\PaymentMethod;
use App\Enums\PaymentTransactionStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Hotel;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\ReservationIntent;
use App\Models\Room;
use App\Models\User;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::preventStrayRequests();
    $this->hotel = Hotel::factory()->create();
    $this->room = Room::factory()->create(['hotel_id' => $this->hotel->id]);
    $this->actor = User::factory()->create(['role' => UserRole::SUPERADMIN]);
});

it('XI-01 denies account deletion that would sever payment ownership', function (string $shape, PaymentTransactionStatus $status, string $endpoint) {
    $target = User::factory()->create($endpoint === 'admin'
        ? ['role' => UserRole::RECEPTIONIST, 'hotel_id' => $this->hotel->id]
        : ['role' => UserRole::CLIENT]);
    $reservation = $shape !== 'intent' ? Reservation::factory()->create([
        'room_id' => $this->room->id, 'user_id' => $target->id, 'total_amount' => '100.00',
    ]) : null;
    $intent = $shape !== 'reservation' ? ReservationIntent::create([
        'user_id' => $target->id, 'hotel_id' => $this->hotel->id, 'room_type' => 'Standard',
        'check_in' => now()->addDay()->toDateString(), 'check_out' => now()->addDays(2)->toDateString(),
        'nights' => 1, 'total_amount' => '100.00', 'currency' => 'ETB',
        'status' => $reservation ? 'confirmed' : 'pending', 'expires_at' => now()->addHour(),
    ]) : null;
    $payment = Payment::create([
        'reservation_id' => $reservation?->id, 'reservation_intent_id' => $intent?->id,
        'amount' => '100.00', 'currency' => 'ETB', 'method' => PaymentMethod::CHAPA,
        'status' => $status, 'transaction_reference' => 'xi01-ownership',
        'meta' => ['evidence' => 'preserve-original'],
    ]);
    $credential = $target->createToken('existing')->accessToken;
    $actor = $endpoint === 'admin'
        ? User::factory()->create(['role' => UserRole::ADMIN, 'hotel_id' => $this->hotel->id])
        : $this->actor;
    $token = $actor->createToken('xi01')->plainTextToken;

    $before = [
        'user' => $target->fresh()->getRawOriginal(),
        'reservation' => $reservation?->fresh()->getRawOriginal(),
        'intent' => $intent?->fresh()->getRawOriginal(),
        'payment' => $payment->fresh()->getRawOriginal(),
        'credential' => $credential->fresh()->getRawOriginal(),
        'audits' => AuditLog::orderBy('id')->get()->map->getRawOriginal()->all(),
    ];

    $this->withToken($token)->deleteJson("/api/{$endpoint}/users/{$target->id}")
        ->assertUnprocessable();

    expect([
        'user' => $target->fresh()?->getRawOriginal(),
        'reservation' => $reservation?->fresh()?->getRawOriginal(),
        'intent' => $intent?->fresh()?->getRawOriginal(),
        'payment' => $payment->fresh()?->getRawOriginal(),
        'credential' => $credential->fresh()?->getRawOriginal(),
        'audits' => AuditLog::orderBy('id')->get()->map->getRawOriginal()->all(),
    ])->toBe($before);
    expect(Payment::count())->toBe(1);
    Http::assertNothingSent();
})->with([
    'combined paid ownership' => ['both', PaymentTransactionStatus::PAID, 'super_admin'],
    'intent-only unresolved initiation' => ['intent', PaymentTransactionStatus::INITIATED, 'super_admin'],
    'reservation-only refunded history' => ['reservation', PaymentTransactionStatus::REFUNDED, 'super_admin'],
    'intent-only failed evidence' => ['intent', PaymentTransactionStatus::FAILED, 'super_admin'],
    'legacy staff reservation ownership' => ['reservation', PaymentTransactionStatus::PAID, 'admin'],
]);

it('XI-01 preserves legitimate unused-account deletion and unrelated financial records', function (string $endpoint) {
    $target = User::factory()->create($endpoint === 'admin'
        ? ['role' => UserRole::RECEPTIONIST, 'hotel_id' => $this->hotel->id]
        : ['role' => UserRole::CLIENT]);
    $reservation = Reservation::factory()->create(['room_id' => $this->room->id]);
    $payment = Payment::create([
        'reservation_id' => $reservation->id, 'amount' => '100.00', 'currency' => 'ETB',
        'method' => PaymentMethod::CASH, 'status' => PaymentTransactionStatus::PAID,
        'transaction_reference' => 'xi01-unrelated',
    ]);
    $before = $payment->fresh()->getRawOriginal();
    $actor = $endpoint === 'admin'
        ? User::factory()->create(['role' => UserRole::ADMIN, 'hotel_id' => $this->hotel->id])
        : $this->actor;
    $this->withToken($actor->createToken('xi01')->plainTextToken)
        ->deleteJson("/api/{$endpoint}/users/{$target->id}")->assertOk();
    $this->assertDatabaseMissing('users', ['id' => $target->id]);
    expect($payment->fresh()->getRawOriginal())->toBe($before);
    Http::assertNothingSent();
})->with(['super_admin', 'admin']);
