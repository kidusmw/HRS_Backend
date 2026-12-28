<?php

use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;
use App\Support\BookedRevenue;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

beforeEach(function () {
    Http::preventStrayRequests();
    $this->travelTo(now()->setDate(2026, 3, 31)->setTime(12, 0));
    $this->hotel = Hotel::factory()->create();
    $this->room = Room::factory()->create(['hotel_id' => $this->hotel->id]);
});

it('IR01 F01 compares the previous calendar month including the checkout day at noon', function (string $checkIn, string $checkOut, float $change, string $formatted) {
    $actor = User::factory()->create(['role' => UserRole::ADMIN, 'hotel_id' => $this->hotel->id]);
    Reservation::factory()->create([
        'room_id' => $this->room->id, 'status' => 'confirmed',
        'check_in' => $checkIn, 'check_out' => $checkOut, 'total_amount' => '100.00',
    ]);
    $response = $this->withToken($actor->createToken('reporting')->plainTextToken)
        ->getJson('/api/admin/dashboard/metrics')->assertOk();
    expect((float) $response->json('kpis.occupancyPct'))->toBe(0.0)
        ->and((float) $response->json('kpis.occupancyChangeFromLastMonth'))->toBe($change)
        ->and($response->json('kpis.occupancyChangeFormatted'))->toBe($formatted);
    Http::assertNothingSent();
})->with([
    ['2026-03-02', '2026-03-04', 0.0, '+0.0'],
    ['2026-02-27', '2026-02-28', -100.0, '-100.0'],
]);

it('IR01 F01 retains historical eligibility and current overdue checked-in occupancy', function () {
    $actor = User::factory()->create(['role' => UserRole::ADMIN, 'hotel_id' => $this->hotel->id]);
    Reservation::factory()->create([
        'room_id' => $this->room->id, 'status' => 'checked_in',
        'check_in' => '2026-03-10', 'check_out' => '2026-03-11', 'total_amount' => '100.00',
    ]);
    Reservation::factory()->create([
        'room_id' => $this->room->id, 'status' => 'checked_out',
        'check_in' => '2026-02-27', 'check_out' => '2026-02-28', 'total_amount' => '100.00',
    ]);
    $response = $this->withToken($actor->createToken('reporting')->plainTextToken)
        ->getJson('/api/admin/dashboard/metrics')->assertOk();
    expect((float) $response->json('kpis.occupancyPct'))->toBe(100.0)
        ->and((float) $response->json('kpis.occupancyChangeFromLastMonth'))->toBe(100.0)
        ->and($response->json('kpis.occupancyChangeFormatted'))->toBe('+100.0');
    Http::assertNothingSent();
});

it('IR01 F02 rejects impossible stored calendar dates before casting or allocation', function (string $checkIn, string $checkOut) {
    if (DB::getDriverName() !== 'sqlite') {
        $this->markTestSkipped('Impossible raw DATE representations are a SQLite legacy fixture.');
    }
    $reservation = Reservation::factory()->create([
        'room_id' => $this->room->id, 'status' => 'confirmed',
        'check_in' => '2026-03-01', 'check_out' => '2026-03-05', 'total_amount' => '100.00',
    ]);
    DB::table('reservations')->where('id', $reservation->id)->update([
        'check_in' => $checkIn, 'check_out' => $checkOut,
    ]);
    $raw = $reservation->fresh();
    expect($raw->getRawOriginal('check_in'))->toBe($checkIn)
        ->and($raw->getRawOriginal('check_out'))->toBe($checkOut);
    Log::spy();
    expect(BookedRevenue::allocation($raw, CarbonImmutable::parse('2026-02-01'), CarbonImmutable::parse('2026-04-01')))
        ->toBe(['nights' => 0, 'minor_units' => 0]);
    Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => $context === ['reservation_id' => $reservation->id])->once();
})->with([
    ['2026-02-29', '2026-03-02'],
    ['2026-02-30', '2026-03-05'],
    ['2026-02-27', '2026-02-30'],
    ['not-a-date', '2026-03-05'],
]);

it('IR01 F02 rejects reversed and zero length stays without manufacturing nights', function (string $checkIn, string $checkOut) {
    $reservation = Reservation::factory()->create([
        'room_id' => $this->room->id, 'status' => 'confirmed',
        'check_in' => '2026-03-01', 'check_out' => '2026-03-05', 'total_amount' => '100.00',
    ]);
    DB::table('reservations')->where('id', $reservation->id)->update([
        'check_in' => $checkIn, 'check_out' => $checkOut,
    ]);
    Log::spy();
    expect(BookedRevenue::allocation($reservation->fresh(), CarbonImmutable::parse('2026-03-01'), CarbonImmutable::parse('2026-04-01')))
        ->toBe(['nights' => 0, 'minor_units' => 0]);
    Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => $context === ['reservation_id' => $reservation->id])->once();
})->with([
    ['2026-03-03', '2026-03-02'],
    ['2026-03-03', '2026-03-03'],
]);

it('IR01 F02 conserves a legitimate leap year stay for each eligible status', function (string $status, array $expected) {
    $reservation = Reservation::factory()->create([
        'room_id' => $this->room->id, 'status' => $status,
        'check_in' => '2024-02-29', 'check_out' => '2024-03-02', 'total_amount' => '100.01',
    ])->fresh();
    expect(BookedRevenue::allocation($reservation, CarbonImmutable::parse('2024-02-29'), CarbonImmutable::parse('2024-03-02')))
        ->toBe($expected);
})->with([
    ['confirmed', ['nights' => 2, 'minor_units' => 10001]],
    ['checked_in', ['nights' => 2, 'minor_units' => 10001]],
    ['checked_out', ['nights' => 2, 'minor_units' => 10001]],
    ['pending', ['nights' => 0, 'minor_units' => 0]],
    ['cancelled', ['nights' => 0, 'minor_units' => 0]],
]);

it('IR01 F02 preserves valid billed nights for an invalid stored amount', function () {
    $reservation = Reservation::factory()->create([
        'room_id' => $this->room->id, 'status' => 'confirmed',
        'check_in' => '2026-03-02', 'check_out' => '2026-03-03', 'total_amount' => '100.00',
    ]);
    DB::table('reservations')->where('id', $reservation->id)->update(['total_amount' => '-1.00']);
    Log::spy();
    expect(BookedRevenue::allocation($reservation->fresh(), CarbonImmutable::parse('2026-03-02'), CarbonImmutable::parse('2026-03-03')))
        ->toBe(['nights' => 1, 'minor_units' => 0]);
    Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => $context === ['reservation_id' => $reservation->id])->once();
});

it('IR01 F02 excludes impossible history from booked revenue ADR RevPAR and billed occupancy', function () {
    if (DB::getDriverName() !== 'sqlite') {
        $this->markTestSkipped('Impossible raw DATE representations are a SQLite legacy fixture.');
    }
    $this->travelTo(now()->setDate(2026, 3, 2)->setTime(12, 0));
    $actor = User::factory()->create(['role' => UserRole::MANAGER, 'hotel_id' => $this->hotel->id]);
    Reservation::factory()->create([
        'room_id' => $this->room->id, 'status' => 'checked_out',
        'check_in' => '2026-03-02', 'check_out' => '2026-03-03', 'total_amount' => '120.00',
    ]);
    foreach (['2026-02-29', '2026-02-30'] as $invalid) {
        $room = Room::factory()->create(['hotel_id' => $this->hotel->id]);
        $reservation = Reservation::factory()->create([
            'room_id' => $room->id, 'status' => 'checked_out',
            'check_in' => '2026-03-02', 'check_out' => '2026-03-03', 'total_amount' => '100.00',
        ]);
        DB::table('reservations')->where('id', $reservation->id)->update(['check_in' => $invalid]);
    }
    $room = Room::factory()->create(['hotel_id' => $this->hotel->id]);
    $invalidAmount = Reservation::factory()->create([
        'room_id' => $room->id, 'status' => 'checked_out',
        'check_in' => '2026-03-02', 'check_out' => '2026-03-03', 'total_amount' => '100.00',
    ]);
    DB::table('reservations')->where('id', $invalidAmount->id)->update(['total_amount' => '-1.00']);

    $this->withToken($actor->createToken('reporting')->plainTextToken);
    $data = $this->getJson('/api/manager/reports?range=today')->assertOk()->json('data');
    expect((float) $data['revenue']['total'])->toBe(120.0)
        ->and((float) collect($data['revenue']['byRoomType'])->sum('revenue'))->toBe(120.0)
        ->and((float) $data['metrics']['adr'])->toBe(60.0)
        ->and((float) $data['metrics']['revpar'])->toBe(30.0)
        ->and((float) $data['occupancy']['rate'])->toBe(50.0);
    $dashboard = $this->getJson('/api/manager/dashboard')->assertOk();
    $trend = collect($dashboard->json('revenueTrends'))->keyBy('month');
    expect((float) $trend['2026-03']['revenue'])->toBe(120.0);
    Http::assertNothingSent();
});
