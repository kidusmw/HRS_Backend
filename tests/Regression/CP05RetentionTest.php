<?php

use App\Enums\PaymentMethod;
use App\Enums\PaymentTransactionStatus;
use App\Enums\RoomStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Hotel;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\ReservationIntent;
use App\Models\Room;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::preventStrayRequests();
    $this->travelTo(now()->setDate(2026, 1, 10)->startOfDay());
    $this->hotel = Hotel::factory()->create();
    $this->room = Room::factory()->create(['hotel_id' => $this->hotel->id]);
    $this->snapshot = fn () => collect(['hotels', 'rooms', 'users', 'reservations', 'reservation_intents', 'payments', 'audit_logs'])
        ->mapWithKeys(fn ($table) => [$table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all()])
        ->all();
});

it('B04 rejects deletion without altering historical or unresolved financial evidence', function (string $target, string $shape, PaymentTransactionStatus $state) {
    $actor = User::factory()->create($target === 'hotel'
        ? ['role' => UserRole::SUPERADMIN]
        : ['role' => UserRole::ADMIN, 'hotel_id' => $this->hotel->id]);
    $customer = User::factory()->create(['role' => UserRole::CLIENT]);
    $reservation = $shape !== 'intent' ? Reservation::factory()->create([
        'room_id' => $this->room->id, 'user_id' => $customer->id, 'status' => 'checked_out',
        'check_in' => '2026-01-01', 'check_out' => '2026-01-03', 'total_amount' => '200.00',
    ]) : null;
    $intent = $shape !== 'reservation' ? ReservationIntent::create([
        'user_id' => $customer->id, 'hotel_id' => $this->hotel->id, 'room_type' => $this->room->type,
        'check_in' => '2026-01-11', 'check_out' => '2026-01-13',
        'nights' => 2, 'total_amount' => '200.00', 'currency' => 'ETB',
        'status' => 'pending', 'expires_at' => now()->addHour(),
    ]) : null;
    Payment::create([
        'reservation_id' => $reservation?->id, 'reservation_intent_id' => $intent?->id,
        'amount' => '200.00', 'currency' => 'ETB', 'method' => PaymentMethod::CHAPA,
        'status' => $state, 'transaction_reference' => 'cp05-retention',
        'meta' => ['evidence' => 'original'],
    ]);
    $this->withToken($actor->createToken('cp05-retention')->plainTextToken);
    $before = ($this->snapshot)();

    $response = $this->deleteJson($target === 'hotel'
        ? "/api/super_admin/hotels/{$this->hotel->id}"
        : "/api/admin/rooms/{$this->room->id}");

    expect(($this->snapshot)())->toBe($before);
    $response->assertUnprocessable();
    Http::assertNothingSent();
})->with([
    'hotel refunded reservation' => ['hotel', 'reservation', PaymentTransactionStatus::REFUNDED],
    'hotel unresolved intent-only payment' => ['hotel', 'intent', PaymentTransactionStatus::INITIATED],
    'hotel failed intent evidence' => ['hotel', 'intent', PaymentTransactionStatus::FAILED],
    'room refunded reservation' => ['room', 'reservation', PaymentTransactionStatus::REFUNDED],
    'room pending linked payment' => ['room', 'both', PaymentTransactionStatus::PENDING],
]);

it('B04 protects a checked-in guest even without payment evidence', function (string $target) {
    $actor = User::factory()->create($target === 'hotel'
        ? ['role' => UserRole::SUPERADMIN]
        : ['role' => UserRole::ADMIN, 'hotel_id' => $this->hotel->id]);
    $this->room->update(['status' => RoomStatus::OCCUPIED]);
    Reservation::factory()->create([
        'room_id' => $this->room->id, 'status' => 'checked_in',
        'check_in' => '2026-01-08', 'check_out' => '2026-01-09',
    ]);
    $this->withToken($actor->createToken('cp05-occupancy')->plainTextToken);
    $before = ($this->snapshot)();

    $response = $this->deleteJson($target === 'hotel'
        ? "/api/super_admin/hotels/{$this->hotel->id}"
        : "/api/admin/rooms/{$this->room->id}");

    expect(($this->snapshot)())->toBe($before);
    $response->assertUnprocessable();
    Http::assertNothingSent();
})->with(['hotel', 'room']);

it('B04 rolls back all related hotel writes if final deletion fails', function () {
    $actor = User::factory()->create(['role' => UserRole::SUPERADMIN]);
    $staff = User::factory()->create(['role' => UserRole::ADMIN, 'hotel_id' => $this->hotel->id]);
    $this->hotel->update(['primary_admin_id' => $staff->id]);
    $this->withToken($actor->createToken('cp05-rollback')->plainTextToken);
    $before = ($this->snapshot)();
    $reached = false;
    Hotel::deleting(function (Hotel $hotel) use (&$reached) {
        if ($hotel->id === $this->hotel->id) {
            $reached = true;
            throw new RuntimeException('Synthetic final hotel deletion failure');
        }
    });

    $this->deleteJson("/api/super_admin/hotels/{$this->hotel->id}")->assertServerError();

    expect($reached)->toBeTrue()
        ->and(($this->snapshot)())->toBe($before);
    Http::assertNothingSent();
});

it('B04 retains authorized unused inventory deletion without touching unrelated financial history', function (string $target) {
    $actor = User::factory()->create($target === 'hotel'
        ? ['role' => UserRole::SUPERADMIN]
        : ['role' => UserRole::ADMIN, 'hotel_id' => $this->hotel->id]);
    $foreignRoom = Room::factory()->create();
    $reservation = Reservation::factory()->create(['room_id' => $foreignRoom->id]);
    $payment = Payment::create([
        'reservation_id' => $reservation->id, 'amount' => '100.00', 'currency' => 'ETB',
        'method' => PaymentMethod::CASH, 'status' => PaymentTransactionStatus::PAID,
        'transaction_reference' => 'cp05-unrelated',
    ]);
    $before = [$reservation->getRawOriginal(), $payment->getRawOriginal()];

    $this->withToken($actor->createToken('cp05-unused')->plainTextToken)
        ->deleteJson($target === 'hotel'
            ? "/api/super_admin/hotels/{$this->hotel->id}"
            : "/api/admin/rooms/{$this->room->id}")
        ->assertOk();

    $this->assertModelMissing($this->room);
    if ($target === 'hotel') {
        $this->assertModelMissing($this->hotel);
    } else {
        $this->assertModelExists($this->hotel);
    }
    expect([$reservation->fresh()->getRawOriginal(), $payment->fresh()->getRawOriginal()])->toBe($before);
    Http::assertNothingSent();
})->with(['hotel', 'room']);
