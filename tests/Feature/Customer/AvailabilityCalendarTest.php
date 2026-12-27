<?php

use App\Enums\RoomStatus;
use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;

beforeEach(function () {
    $this->hotel = Hotel::factory()->create();
    $this->room = Room::factory()->create(['hotel_id' => $this->hotel->id, 'type' => 'Standard', 'status' => RoomStatus::AVAILABLE]);
    $this->actor = User::factory()->create(['hotel_id' => $this->hotel->id, 'role' => UserRole::RECEPTIONIST]);
});

function hrsCalendarUrl($test, string $surface, string $kind): string
{
    if ($surface === 'receptionist') {
        $test->actingAs($test->actor, 'sanctum');

        return "/api/receptionist/availability/$kind";
    }

    return "/api/customer/hotels/{$test->hotel->id}/availability/$kind";
}

it('excludes foreign and unavailable rooms from calendar capacity', function (string $surface) {
    $this->room->update(['status' => RoomStatus::MAINTENANCE]);
    Room::factory()->create(['type' => 'Standard', 'status' => RoomStatus::AVAILABLE]);
    $in = hrsCalendarUrl($this, $surface, 'checkin-dates');
    $out = hrsCalendarUrl($this, $surface, 'checkout-dates');
    $this->getJson($in.'?room_type=Standard&start=2026-03-10&days=3')->assertOk()
        ->assertExactJson(['data' => ['2026-03-10', '2026-03-11', '2026-03-12']]);
    $this->getJson($out.'?room_type=Standard&check_in=2026-03-10&days=3')->assertOk()
        ->assertExactJson(['data' => ['2026-03-11', '2026-03-12', '2026-03-13']]);
})->with(['customer', 'receptionist']);

it('blocks genuine overlapping stays but permits an alternate local room', function (string $surface) {
    Reservation::factory()->create(['room_id' => $this->room->id, 'status' => 'confirmed', 'check_in' => '2026-03-10', 'check_out' => '2026-03-14']);
    $in = hrsCalendarUrl($this, $surface, 'checkin-dates');
    $out = hrsCalendarUrl($this, $surface, 'checkout-dates');
    $this->getJson($in.'?room_type=Standard&start=2026-03-11&days=2')->assertOk()
        ->assertExactJson(['data' => ['2026-03-11', '2026-03-12']]);
    $this->getJson($out.'?room_type=Standard&check_in=2026-03-11&days=2')->assertOk()
        ->assertExactJson(['data' => ['2026-03-12', '2026-03-13']]);
    Room::factory()->create(['hotel_id' => $this->hotel->id, 'type' => 'Standard', 'status' => RoomStatus::AVAILABLE]);
    $this->getJson($in.'?room_type=Standard&start=2026-03-11&days=2')->assertOk()->assertExactJson(['data' => []]);
    $this->getJson($out.'?room_type=Standard&check_in=2026-03-11&days=2')->assertOk()->assertExactJson(['data' => []]);
})->with(['customer', 'receptionist']);

it('validates calendar range and room type', function (string $surface) {
    $this->getJson(hrsCalendarUrl($this, $surface, 'checkin-dates').'?days=181')
        ->assertUnprocessable()->assertJsonValidationErrors(['room_type', 'start', 'days']);
    $this->getJson(hrsCalendarUrl($this, $surface, 'checkout-dates').'?days=0')
        ->assertUnprocessable()->assertJsonValidationErrors(['room_type', 'check_in', 'days']);
})->with(['customer', 'receptionist']);

it('requires receptionist authentication on private availability routes', function () {
    $this->getJson('/api/receptionist/availability/checkin-dates')->assertUnauthorized();
    $this->getJson('/api/receptionist/availability/checkout-dates')->assertUnauthorized();
    $this->actingAs(User::factory()->create(), 'sanctum')->getJson('/api/receptionist/availability/checkin-dates')->assertForbidden();
});
