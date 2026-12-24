<?php

use App\Enums\UserRole;
use App\Models\AttendanceRecord;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Models\ReservationOverride;
use App\Models\Room;
use App\Models\User;
use App\Services\AuditLogger;

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 3, 10)->setTime(8, 0));
    $this->hotel = Hotel::factory()->create();
    $this->manager = User::factory()->create(['hotel_id' => $this->hotel->id, 'role' => UserRole::MANAGER]);
    $this->employee = User::factory()->create(['hotel_id' => $this->hotel->id, 'role' => UserRole::RECEPTIONIST, 'supervisor_id' => $this->manager->id]);
    $this->foreign = User::factory()->create(['hotel_id' => Hotel::factory()->create()->id, 'role' => UserRole::RECEPTIONIST]);
    $this->actingAs($this->manager, 'sanctum');
});

it('derives attendance from the first login and only includes local receptionists', function () {
    AuditLogger::log('user.login', $this->employee, $this->hotel->id);
    $this->travelTo(now()->setTime(10, 0));
    AuditLogger::log('user.login', $this->employee, $this->hotel->id);
    AuditLogger::log('user.login', $this->foreign, $this->foreign->hotel_id);
    $url = '/api/manager/attendance?date=2026-03-10';
    $this->getJson($url)->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.employeeId', $this->employee->id)
        ->assertJsonPath('data.0.status', 'present');
    $this->getJson($url)->assertOk()->assertJsonCount(1, 'data');
    $this->assertDatabaseCount('attendance_records', 1);
});

it('classifies late and absent employees using existing attendance rules', function (string $kind) {
    if ($kind === 'late') {
        $this->travelTo(now()->setTime(9, 1));
        AuditLogger::log('user.login', $this->employee, $this->hotel->id);
    }
    $this->getJson('/api/manager/attendance?date=2026-03-10')->assertOk()
        ->assertJsonPath('data.0.status', $kind);
})->with(['late', 'absent']);

it('records explicit attendance in the local hotel', function () {
    $this->postJson('/api/manager/attendance', ['user_id' => $this->employee->id, 'date' => '2026-03-10',
        'status' => 'on_leave', 'note' => 'Approved leave'])->assertCreated();
    $record = AttendanceRecord::sole();
    expect($record->hotel_id)->toBe($this->hotel->id)->and($record->status)->toBe('on_leave');
    $this->getJson('/api/manager/attendance?date=2026-03-10')->assertOk()
        ->assertJsonPath('data.0.status', 'on_leave');
});

it('rejects foreign employees and non-receptionists in attendance writes', function (string $target) {
    $id = $target === 'foreign' ? $this->foreign->id : $this->manager->id;
    $this->postJson('/api/manager/attendance', ['user_id' => $id, 'date' => '2026-03-10', 'status' => 'present'])
        ->assertUnprocessable()->assertJsonValidationErrors('user_id');
    $this->assertDatabaseCount('attendance_records', 0);
})->with(['foreign', 'manager']);

it('records a local reservation override and its audit trail', function () {
    $reservation = Reservation::factory()->create(['room_id' => Room::factory()->create(['hotel_id' => $this->hotel->id])->id, 'status' => 'pending']);
    $this->postJson('/api/manager/overrides', ['booking_id' => $reservation->id, 'new_status' => 'cancelled', 'note' => 'Synthetic cancellation'])->assertCreated();
    expect($reservation->fresh()->status)->toBe('cancelled');
    $override = ReservationOverride::sole();
    expect($override->reservation_id)->toBe($reservation->id)->and($override->manager_id)->toBe($this->manager->id);
    $this->assertDatabaseHas('audit_logs', ['action' => 'reservation.override', 'user_id' => $this->manager->id]);
    $foreign = Reservation::factory()->create();
    ReservationOverride::create(['reservation_id' => $foreign->id, 'manager_id' => $this->foreign->id, 'new_status' => 'cancelled']);
    $this->getJson('/api/manager/overrides')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $override->id);
});

it('rejects overrides of foreign reservations', function () {
    $reservation = Reservation::factory()->create(['status' => 'pending']);
    $this->postJson('/api/manager/overrides', ['booking_id' => $reservation->id, 'new_status' => 'cancelled'])->assertForbidden();
    expect($reservation->fresh()->status)->toBe('pending');
    $this->assertDatabaseCount('reservation_overrides', 0);
});
