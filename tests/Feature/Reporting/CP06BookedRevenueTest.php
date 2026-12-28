<?php

use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::preventStrayRequests();
    $this->travelTo(now()->setDate(2026, 2, 1)->startOfDay());
    $this->hotel = Hotel::factory()->create();
    $this->room = Room::factory()->create(['hotel_id' => $this->hotel->id, 'price' => '100.00', 'type' => 'Standard']);
});

it('B05 reports stored booked revenue consistently across month boundaries and price changes', function (string $role, string $endpoint, string $key, string $january, string $february) {
    $actor = User::factory()->create(['role' => UserRole::from($role), 'hotel_id' => $role === 'superadmin' ? null : $this->hotel->id]);
    $reservation = Reservation::factory()->create([
        'room_id' => $this->room->id, 'status' => 'checked_out',
        'check_in' => '2026-01-31', 'check_out' => '2026-02-03',
        'total_amount' => '100.01', 'created_at' => '2026-01-15 12:00:00',
    ]);
    foreach (['cancelled', 'pending'] as $status) {
        Reservation::factory()->create([
            'room_id' => $this->room->id, 'status' => $status,
            'check_in' => '2026-01-31', 'check_out' => '2026-02-03',
            'total_amount' => '900.00', 'created_at' => '2026-01-15 12:00:00',
        ]);
    }
    if ($role !== 'superadmin') {
        Reservation::factory()->create([
            'status' => 'checked_out', 'check_in' => '2026-01-31',
            'check_out' => '2026-02-03', 'total_amount' => '900.00',
            'created_at' => '2026-01-15 12:00:00',
        ]);
    }
    $this->withToken($actor->createToken('reporting')->plainTextToken);

    $assertRevenue = function () use ($endpoint, $key, $january, $february, $role) {
        $response = $this->getJson($endpoint)->assertOk();
        $trend = collect($response->json($key))->keyBy('month');
        expect($trend)->toHaveCount(6)
            ->and((float) $trend[$january]['revenue'])->toBe(33.34)
            ->and((float) $trend[$february]['revenue'])->toBe(66.67)
            ->and(round((float) $trend->sum('revenue'), 2))->toBe(100.01);
        if ($role === 'admin') {
            expect((float) $response->json('monthlyRevenue'))->toBe(66.67);
        }
    };

    $assertRevenue();
    $this->room->update(['price' => '250.00']);
    $assertRevenue();
    expect($reservation->fresh()->total_amount)->toBe('100.01');
    Http::assertNothingSent();
})->with([
    ['superadmin', '/api/super_admin/dashboard/metrics', 'bookingTrends', 'Jan', 'Feb'],
    ['admin', '/api/admin/dashboard/metrics', 'revenueTrends', 'Jan', 'Feb'],
    ['manager', '/api/manager/dashboard', 'revenueTrends', '2026-01', '2026-02'],
]);

it('B05 excludes checkout day from booked revenue across dashboard reporting surfaces', function (string $role, string $endpoint, string $key, string $january, string $february) {
    $actor = User::factory()->create(['role' => UserRole::from($role), 'hotel_id' => $role === 'superadmin' ? null : $this->hotel->id]);
    Reservation::factory()->create([
        'room_id' => $this->room->id, 'status' => 'checked_out',
        'check_in' => '2026-01-31', 'check_out' => '2026-02-01',
        'total_amount' => '100.00', 'created_at' => '2026-01-30 12:00:00',
    ]);
    $response = $this->withToken($actor->createToken('checkout-report')->plainTextToken)
        ->getJson($endpoint)->assertOk();
    $trend = collect($response->json($key))->keyBy('month');
    expect((float) $trend[$january]['revenue'])->toBe(100.0)
        ->and((float) $trend[$february]['revenue'])->toBe(0.0)
        ->and((float) $trend->sum('revenue'))->toBe(100.0);
    if ($role === 'admin') {
        expect((float) $response->json('monthlyRevenue'))->toBe(0.0);
    }
    Http::assertNothingSent();
})->with([
    ['superadmin', '/api/super_admin/dashboard/metrics', 'bookingTrends', 'Jan', 'Feb'],
    ['admin', '/api/admin/dashboard/metrics', 'revenueTrends', 'Jan', 'Feb'],
    ['manager', '/api/manager/dashboard', 'revenueTrends', '2026-01', '2026-02'],
]);

it('B05 manager report uses billed nights and historical booked amount for revenue ADR and RevPAR', function () {
    $actor = User::factory()->create(['role' => UserRole::MANAGER, 'hotel_id' => $this->hotel->id]);
    Room::factory()->create(['hotel_id' => $this->hotel->id]);
    Reservation::factory()->create([
        'room_id' => $this->room->id, 'status' => 'checked_out',
        'check_in' => '2026-01-31', 'check_out' => '2026-02-03', 'total_amount' => '100.01',
    ]);
    Reservation::factory()->create([
        'room_id' => $this->room->id, 'status' => 'checked_out',
        'check_in' => '2026-01-31', 'check_out' => '2026-02-01', 'total_amount' => '100.00',
    ]);
    Reservation::factory()->create([
        'status' => 'checked_out', 'check_in' => '2026-01-31',
        'check_out' => '2026-02-03', 'total_amount' => '900.00',
    ]);
    $this->withToken($actor->createToken('manager-report')->plainTextToken);
    $assertRevenue = function () {
        $data = $this->getJson('/api/manager/reports?range=today')->assertOk()->json('data');
        expect((float) $data['revenue']['total'])->toBe(33.34)
            ->and((float) collect($data['revenue']['byRoomType'])->sum('revenue'))->toBe(33.34)
            ->and((float) $data['metrics']['adr'])->toBe(33.34)
            ->and((float) $data['metrics']['revpar'])->toBe(16.67)
            ->and((float) $data['occupancy']['rate'])->toBe(50.0);
    };
    $assertRevenue();
    $this->room->update(['price' => '250.00']);
    $assertRevenue();
    Http::assertNothingSent();
});
