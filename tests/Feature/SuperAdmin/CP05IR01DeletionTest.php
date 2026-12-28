<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Hotel;
use App\Models\HotelSetting;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::preventStrayRequests();
    $this->travelTo(now()->setDate(2026, 1, 10)->startOfDay());
    $this->hotel = Hotel::factory()->create();
    $this->room = Room::factory()->create(['hotel_id' => $this->hotel->id]);
    $this->admin = User::factory()->create(['role' => UserRole::ADMIN, 'hotel_id' => $this->hotel->id]);
    $this->hotel->update(['primary_admin_id' => $this->admin->id]);
    HotelSetting::setValue($this->hotel->id, 'check_in_time', '14:00');
    $this->snapshot = fn () => collect(['hotels', 'rooms', 'users', 'reservations', 'reservation_intents', 'payments', 'hotel_settings', 'audit_logs'])
        ->mapWithKeys(fn ($table) => [$table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all()])
        ->all();
});

it('F04 preserves unpaid pending active reservations during inventory deletion', function (string $target, string $departure) {
    $actor = $target === 'hotel' ? User::factory()->create(['role' => UserRole::SUPERADMIN]) : $this->admin;
    $reservation = Reservation::factory()->create([
        'room_id' => $this->room->id,
        'status' => 'pending',
        'check_in' => $departure === '2026-01-10' ? '2026-01-09' : '2026-01-11',
        'check_out' => $departure,
    ]);
    expect(Payment::where('reservation_id', $reservation->id)->exists())->toBeFalse();
    $this->withToken($actor->createToken('pending-retention')->plainTextToken);
    $before = ($this->snapshot)();

    $response = $this->deleteJson($target === 'hotel'
        ? '/api/super_admin/hotels/'.$this->hotel->id
        : '/api/admin/rooms/'.$this->room->id);

    expect(($this->snapshot)())->toBe($before);
    $response->assertUnprocessable();
    Http::assertNothingSent();
})->with([
    'room future' => ['room', '2026-01-13'],
    'hotel future' => ['hotel', '2026-01-13'],
    'room inclusive departure' => ['room', '2026-01-10'],
    'hotel inclusive departure' => ['hotel', '2026-01-10'],
]);

it('F04 does not commit partial changes when a model cancels deletion', function (string $target) {
    $actor = $target === 'hotel' ? User::factory()->create(['role' => UserRole::SUPERADMIN]) : $this->admin;
    $this->withToken($actor->createToken('cancel-deletion')->plainTextToken);
    $before = ($this->snapshot)();
    $reached = false;
    $tentative = false;
    $model = $target === 'hotel' ? Hotel::class : Room::class;
    $model::deleting(function () use (&$reached, &$tentative, $target) {
        $reached = true;
        $tentative = $target === 'room' || ($this->admin->fresh()->hotel_id === null
            && AuditLog::where('action', 'hotel.deleted')->exists());

        return false;
    });

    $response = $this->deleteJson($target === 'hotel'
        ? '/api/super_admin/hotels/'.$this->hotel->id
        : '/api/admin/rooms/'.$this->room->id);

    expect($reached)->toBeTrue()->and($tentative)->toBeTrue()
        ->and(($this->snapshot)())->toBe($before);
    $response->assertServerError();
    Http::assertNothingSent();
})->with(['hotel', 'room']);

it('F04 permits existing cancelled unlinked inventory deletion', function (string $target) {
    $actor = $target === 'hotel' ? User::factory()->create(['role' => UserRole::SUPERADMIN]) : $this->admin;
    $reservation = Reservation::factory()->create([
        'room_id' => $this->room->id, 'status' => 'cancelled',
        'check_in' => '2026-01-11', 'check_out' => '2026-01-13',
    ]);
    $this->withToken($actor->createToken('cancelled-control')->plainTextToken)
        ->deleteJson($target === 'hotel' ? '/api/super_admin/hotels/'.$this->hotel->id : '/api/admin/rooms/'.$this->room->id)
        ->assertOk();

    $this->assertModelMissing($reservation);
    $this->assertModelMissing($this->room);
    if ($target === 'hotel') {
        $this->assertModelMissing($this->hotel);
    } else {
        $this->assertModelExists($this->hotel);
    }
    Http::assertNothingSent();
})->with(['hotel', 'room']);
