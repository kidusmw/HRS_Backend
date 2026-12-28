<?php

use App\Models\Reservation;
use App\Models\Room;
use App\Services\MetricService;

it('B05 preserves historical booked revenue after a room price change', function () {
    $this->travelTo(now()->setDate(2026, 2, 15)->startOfDay());
    $room = Room::factory()->create(['price' => 100]);
    Reservation::factory()->create(['room_id' => $room->id, 'status' => 'checked_out', 'check_in' => '2026-02-05', 'check_out' => '2026-02-07', 'total_amount' => 200]);
    $revenue = fn () => (float) collect(app(MetricService::class)->getDashboardMetrics()['bookingTrends'])->firstWhere('month', 'Feb')['revenue'];
    expect($revenue())->toBe(200.0);
    $room->update(['price' => 150]);
    expect($revenue())->toBe(200.0);
});

it('B05 conserves booked revenue across a month boundary', function () {
    $this->travelTo(now()->setDate(2026, 2, 15)->startOfDay());
    $room = Room::factory()->create(['price' => 100]);
    Reservation::factory()->create(['room_id' => $room->id, 'status' => 'checked_out', 'check_in' => '2026-01-29', 'check_out' => '2026-02-03', 'total_amount' => 500]);
    $trends = collect(app(MetricService::class)->getDashboardMetrics()['bookingTrends'])->keyBy('month');
    // Five billed nights: Jan 29,30,31 and Feb 1,2. Checkout is not billed.
    expect((float) $trends['Jan']['revenue'])->toBe(300.0)
        ->and((float) $trends['Feb']['revenue'])->toBe(200.0)
        ->and((float) $trends->sum('revenue'))->toBe(500.0);
});
