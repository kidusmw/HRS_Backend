<?php

use App\Enums\RoomStatus;
use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;
use App\Services\MetricService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::preventStrayRequests();
    $this->travelTo(now()->setDate(2026, 3, 31)->setTime(12, 0));
    $this->hotel = Hotel::factory()->create();
});

it('S03 preserves calendar-day reservation reporting and distinct physical occupancy', function () {
    $occupied = Room::factory()->create(['hotel_id' => $this->hotel->id, 'status' => RoomStatus::OCCUPIED]);
    $departing = Room::factory()->create(['hotel_id' => $this->hotel->id, 'status' => RoomStatus::AVAILABLE]);
    Room::factory()->create(['hotel_id' => $this->hotel->id, 'status' => RoomStatus::AVAILABLE]);
    Reservation::factory()->create([
        'room_id' => $occupied->id, 'status' => 'checked_in',
        'check_in' => '2026-03-28', 'check_out' => '2026-03-30', 'total_amount' => '200.00',
    ]);
    Reservation::factory()->create([
        'room_id' => $departing->id, 'status' => 'confirmed',
        'check_in' => '2026-03-30', 'check_out' => '2026-03-31', 'total_amount' => '100.00',
    ]);
    Reservation::factory()->create([
        'status' => 'confirmed', 'check_in' => '2026-03-30',
        'check_out' => '2026-03-31', 'total_amount' => '100.00',
    ]);

    $admin = User::factory()->create(['hotel_id' => $this->hotel->id, 'role' => UserRole::ADMIN]);
    $manager = User::factory()->create(['hotel_id' => $this->hotel->id, 'role' => UserRole::MANAGER]);
    $managerResult = $this->withToken($manager->createToken('reporting')->plainTextToken)
        ->getJson('/api/manager/dashboard')->assertOk();
    // Physical room state is distinct from the admin's scheduled-or-in-house metric.
    expect((float) $managerResult->json('kpis.occupancyPct'))->toBe(33.33);

    auth()->forgetGuards();
    $this->withToken($admin->createToken('reporting')->plainTextToken)
        ->getJson('/api/admin/dashboard/metrics')->assertOk()
        ->assertJsonPath('kpis.activeReservationsToday', 2)
        ->assertJsonPath('kpis.roomsAvailable', 1)
        ->assertJsonPath('kpis.occupancyPct', 66.7);
    Http::assertNothingSent();
});

it('S03 emits consecutive unique reporting months even on the 31st', function (string $role, string $endpoint, string $trendKey) {
    $actor = User::factory()->create([
        'role' => UserRole::from($role),
        'hotel_id' => $role === 'superadmin' ? null : $this->hotel->id,
    ]);
    $room = Room::factory()->create(['hotel_id' => $this->hotel->id]);
    foreach (['2026-02-15', '2026-03-15'] as $date) {
        Reservation::factory()->create([
            'room_id' => $room->id, 'status' => 'confirmed',
            'check_in' => $date, 'check_out' => substr($date, 0, 8).'16',
            'created_at' => $date.' 12:00:00', 'total_amount' => '100.00',
        ]);
    }

    $response = $this->withToken($actor->createToken('reporting')->plainTextToken)
        ->getJson($endpoint)->assertOk();
    expect(array_column($response->json($trendKey), 'month'))->toBe(['Oct', 'Nov', 'Dec', 'Jan', 'Feb', 'Mar']);
    $bookings = collect($response->json('bookingTrends'))->keyBy('month');
    expect($bookings['Feb']['bookings'])->toBe(1)
        ->and($bookings['Mar']['bookings'])->toBe(1)
        ->and($bookings->sum('bookings'))->toBe(2);
    Http::assertNothingSent();
})->with([
    ['admin', '/api/admin/dashboard/metrics', 'bookingTrends'],
    ['superadmin', '/api/super_admin/dashboard/metrics', 'occupancyTrends'],
]);

it('S03 measures bounded superadmin reporting queries without materializing active room IDs', function () {
    $room = Room::factory()->create(['hotel_id' => $this->hotel->id, 'status' => RoomStatus::AVAILABLE]);
    Room::factory()->create(['hotel_id' => $this->hotel->id, 'status' => RoomStatus::AVAILABLE]);
    Reservation::factory()->count(12)->create([
        'room_id' => $room->id, 'status' => 'confirmed',
        'check_in' => '2026-03-30', 'check_out' => '2026-04-01', 'total_amount' => '100.00',
    ]);
    $roles = [];
    foreach (UserRole::cases() as $role) {
        $roles[$role->value === 'superadmin' ? 'super_admin' : $role->value] = User::where('role', $role)->count();
    }

    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        $metrics = app(MetricService::class)->getDashboardMetrics();
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    expect($metrics['usersByRole'])->toBe($roles)
        ->and($metrics['rooms']['occupied'])->toBe(1)
        ->and($metrics['rooms']['available'])->toBe(1)
        ->and($metrics['totalBookings'])->toBe(12);
    $standaloneRoomIds = count(array_filter($queries, fn ($entry) => preg_match('/^select\s+(?:distinct\s+)?"room_id"\s+from\s+"reservations"/i', $entry['query']) === 1));
    // Emit only non-sensitive counts, not raw SQL, parameters or customer data.
    fwrite(STDOUT, 'CP06_S03_QUERY_EVIDENCE '.json_encode(['queries' => count($queries), 'standalone_room_id_queries' => $standaloneRoomIds], JSON_THROW_ON_ERROR).PHP_EOL);
    expect(count($queries))->toBeLessThanOrEqual(25)
        ->and($standaloneRoomIds)->toBe(0);
    Http::assertNothingSent();
});
