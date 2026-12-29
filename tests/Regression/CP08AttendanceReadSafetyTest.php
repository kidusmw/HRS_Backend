<?php

use App\Models\AttendanceRecord;
use App\Models\Hotel;
use App\Models\User;
use App\Services\AuditLogger;

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 3, 10)->setTime(8, 0));
    $this->hotel = Hotel::factory()->create();
    $this->manager = User::factory()->manager($this->hotel)->create();
    $this->employee = User::factory()->receptionist($this->hotel)->create([
        'supervisor_id' => $this->manager->id,
    ]);
    $this->foreign = User::factory()->receptionist(Hotel::factory()->create())->create();

    $this->actingAs($this->manager, 'sanctum');
});

it('CP08 attendance GET derives current-day status without persisting a stale absence', function () {
    $url = '/api/manager/attendance?date=2026-03-10';
    $this->getJson($url)->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.employeeId', $this->employee->id)
        ->assertJsonPath('data.0.status', 'absent');
    $this->assertDatabaseCount('attendance_records', 0);

    $this->travelTo(now()->setTime(9, 15));
    AuditLogger::log('user.login', $this->employee, $this->hotel->id);
    AuditLogger::log('user.login', $this->foreign, $this->foreign->hotel_id);

    $this->getJson($url)->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.employeeId', $this->employee->id)
        ->assertJsonPath('data.0.status', 'late')
        ->assertJsonPath('data.0.id', null);
    $this->assertDatabaseCount('attendance_records', 0);
});

it('CP08 attendance GET does not materialize derived records on other calendar dates', function (string $date) {
    $this->getJson('/api/manager/attendance?date='.$date)->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.employeeId', $this->employee->id)
        ->assertJsonPath('data.0.id', null);
    $this->assertDatabaseCount('attendance_records', 0);
})->with(['2026-03-09', '2026-03-11']);

it('CP08 attendance GET preserves explicit manual attendance even after a login', function () {
    $record = AttendanceRecord::create([
        'user_id' => $this->employee->id,
        'hotel_id' => $this->hotel->id,
        'date' => '2026-03-10',
        'status' => 'on_leave',
        'note' => 'Approved leave',
    ]);
    $snapshot = $record->fresh()->getRawOriginal();
    AuditLogger::log('user.login', $this->employee, $this->hotel->id);

    $this->getJson('/api/manager/attendance?date=2026-03-10')->assertOk()
        ->assertJsonPath('data.0.id', $record->id)
        ->assertJsonPath('data.0.status', 'on_leave')
        ->assertJsonPath('data.0.note', 'Approved leave');

    expect($record->fresh()->getRawOriginal())->toBe($snapshot);
    $this->assertDatabaseCount('attendance_records', 1);
});

it('CP08 attendance GET rejects invalid query inputs without mutating records', function (string $query, string $field) {
    $this->getJson('/api/manager/attendance?'.$query)
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    $this->assertDatabaseCount('attendance_records', 0);
})->with([
    ['per_page=0', 'per_page'],
    ['per_page=-1', 'per_page'],
    ['per_page=101', 'per_page'],
    ['page=0', 'page'],
    ['page=-1', 'page'],
    ['date=not-a-date', 'date'],
    ['date=2026-02-30', 'date'],
    ['user_id=not-an-id', 'user_id'],
]);

it('CP08 attendance GET keeps valid employee filtering tenant scoped without writes', function () {
    $this->getJson('/api/manager/attendance?user_id='.$this->foreign->id)
        ->assertOk()
        ->assertJsonCount(0, 'data');

    $this->getJson('/api/manager/attendance?user_id='.$this->employee->id.'&per_page=1&page=1')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.employeeId', $this->employee->id)
        ->assertJsonPath('meta.total', 1);

    $this->assertDatabaseCount('attendance_records', 0);
});
