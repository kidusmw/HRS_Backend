<?php

use App\Enums\UserRole;
use App\Models\AttendanceRecord;
use App\Models\AuditLog;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 3, 10)->setTime(10, 0));
    $this->hotel = Hotel::factory()->create();
    $this->oldHotel = Hotel::factory()->create();
    $this->manager = User::factory()->create([
        'role' => UserRole::MANAGER, 'hotel_id' => $this->hotel->id,
    ]);
    $this->oldManager = User::factory()->create([
        'role' => UserRole::MANAGER, 'hotel_id' => $this->oldHotel->id,
        'name' => 'ForeignSupervisorMarker',
        'email' => 'foreign-supervisor@example.test',
    ]);
    $this->employee = User::factory()->create([
        'role' => UserRole::RECEPTIONIST, 'hotel_id' => $this->oldHotel->id,
        'supervisor_id' => $this->oldManager->id,
    ]);
    $this->loginEvent = fn ($hotelId, string $time) => AuditLog::create([
        'user_id' => $this->employee->id, 'hotel_id' => $hotelId,
        'action' => 'user.login', 'timestamp' => '2026-03-10 '.$time,
        'meta' => [],
    ]);
    $this->attendance = fn ($hotelId, string $status, string $note) => AttendanceRecord::create([
        'user_id' => $this->employee->id, 'hotel_id' => $hotelId,
        'date' => '2026-03-10', 'status' => $status, 'note' => $note,
    ]);
});

it('S1 denies every hotel-scoped manager read without a hotel assignment', function (string $path) {
    $unassigned = User::factory()->create(['role' => UserRole::MANAGER, 'hotel_id' => null]);
    $other = User::factory()->create([
        'role' => UserRole::RECEPTIONIST, 'hotel_id' => null,
        'name' => 'UnrelatedEmployeeMarker',
    ]);
    $this->actingAs($unassigned, 'sanctum');

    $this->getJson('/api/manager/'.$path)->assertForbidden()
        ->assertDontSee($other->name)->assertDontSee($other->email);

    $this->assertDatabaseCount('attendance_records', 0);
    $this->assertDatabaseCount('notification_reads', 0);
})->with([
    'dashboard', 'employees', 'attendance?date=2026-03-10', 'overrides',
    'alerts', 'bookings', 'reports', 'occupancy', 'notifications', 'activities',
]);

it('S1 rejects unassigned manager attendance creation before mutation', function () {
    $unassigned = User::factory()->create(['role' => UserRole::MANAGER, 'hotel_id' => null]);
    $other = User::factory()->create(['role' => UserRole::RECEPTIONIST, 'hotel_id' => null]);
    $this->actingAs($unassigned, 'sanctum')
        ->postJson('/api/manager/attendance', [
            'user_id' => $other->id, 'date' => '2026-03-10', 'status' => 'present',
        ])->assertForbidden();

    $this->assertDatabaseCount('attendance_records', 0);
});

it('S1 rejects unassigned manager acknowledgement of an unrelated null-hotel log', function () {
    $unassigned = User::factory()->create(['role' => UserRole::MANAGER, 'hotel_id' => null]);
    $log = AuditLog::create([
        'user_id' => $this->oldManager->id, 'hotel_id' => null,
        'action' => 'user.created', 'timestamp' => now(), 'meta' => [],
    ]);

    $this->actingAs($unassigned, 'sanctum')
        ->patchJson('/api/manager/notifications/'.$log->id.'/read')
        ->assertForbidden();

    $this->assertDatabaseCount('notification_reads', 0);
});

it('S1 rejects an unassigned manager override without changing reservations or logs', function () {
    $unassigned = User::factory()->create(['role' => UserRole::MANAGER, 'hotel_id' => null]);
    $reservation = Reservation::factory()->create([
        'room_id' => Room::factory()->create(['hotel_id' => $this->hotel->id])->id,
        'status' => 'pending',
    ]);
    $before = AuditLog::count();

    $this->actingAs($unassigned, 'sanctum')->postJson('/api/manager/overrides', [
        'booking_id' => $reservation->id, 'new_status' => 'cancelled', 'note' => 'Synthetic',
    ])->assertForbidden();

    expect($reservation->fresh()->status)->toBe('pending')
        ->and(AuditLog::count())->toBe($before);
    $this->assertDatabaseCount('reservation_overrides', 0);
});

it('S2 selects attendance belonging to the current tenant without rewriting old hotel history', function () {
    $old = ($this->attendance)($this->oldHotel->id, 'on_leave', 'PrivateForeignAttendanceMarker');
    $this->employee->update(['hotel_id' => $this->hotel->id]);
    $local = ($this->attendance)($this->hotel->id, 'late', 'LocalAttendanceMarker');
    $oldSnapshot = $old->fresh()->getRawOriginal();
    $localSnapshot = $local->fresh()->getRawOriginal();

    $this->actingAs($this->manager, 'sanctum')
        ->getJson('/api/manager/attendance?date=2026-03-10&user_id='.$this->employee->id)
        ->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $local->id)
        ->assertJsonPath('data.0.status', 'late')
        ->assertJsonPath('data.0.note', 'LocalAttendanceMarker')
        ->assertDontSee('PrivateForeignAttendanceMarker');

    expect($old->fresh()->getRawOriginal())->toBe($oldSnapshot)
        ->and($local->fresh()->getRawOriginal())->toBe($localSnapshot);
    $this->assertDatabaseCount('attendance_records', 2);
});

it('S2 creates local attendance without importing a prior hotel attendance record', function () {
    $old = ($this->attendance)($this->oldHotel->id, 'on_leave', 'PrivateForeignAttendanceMarker');
    $snapshot = $old->fresh()->getRawOriginal();
    $this->employee->update(['hotel_id' => $this->hotel->id]);

    $this->actingAs($this->manager, 'sanctum')
        ->getJson('/api/manager/attendance?date=2026-03-10')
        ->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.status', 'absent')
        ->assertDontSee('PrivateForeignAttendanceMarker');

    $this->assertDatabaseHas('attendance_records', [
        'user_id' => $this->employee->id, 'hotel_id' => $this->hotel->id, 'status' => 'absent',
    ]);
    expect($old->fresh()->getRawOriginal())->toBe($snapshot);
    $this->assertDatabaseCount('attendance_records', 2);
});

it('S2 derives attendance only from login events recorded in the current tenant', function (bool $hasLocalLogin) {
    $old = ($this->loginEvent)($this->oldHotel->id, '08:00:00');
    ($this->loginEvent)(null, '08:30:00');
    $snapshot = $old->fresh()->getRawOriginal();
    $this->employee->update(['hotel_id' => $this->hotel->id]);
    if ($hasLocalLogin) {
        ($this->loginEvent)($this->hotel->id, '09:30:00');
    }

    $this->actingAs($this->manager, 'sanctum')
        ->getJson('/api/manager/attendance?date=2026-03-10')
        ->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.status', $hasLocalLogin ? 'late' : 'absent')
        ->assertJsonPath('data.0.note', $hasLocalLogin ? 'Auto-calculated from login time: 09:30' : 'No login recorded');

    $local = AttendanceRecord::sole();
    expect($local->hotel_id)->toBe($this->hotel->id)
        ->and($old->fresh()->getRawOriginal())->toBe($snapshot);
})->with([false, true]);

it('S2 does not disclose or search by a stale foreign supervisor in employee listings', function () {
    $this->employee->update(['hotel_id' => $this->hotel->id]);
    $this->actingAs($this->manager, 'sanctum');
    $this->getJson('/api/manager/employees')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $this->employee->id)
        ->assertJsonPath('data.0.underSupervision', false)
        ->assertJsonPath('data.0.managerName', null)
        ->assertDontSee('ForeignSupervisorMarker');
    $this->getJson('/api/manager/employees?search=ForeignSupervisorMarker')
        ->assertOk()->assertJsonCount(0, 'data');
});

it('S2 does not disclose a stale foreign supervisor in hotel admin staff resources', function (string $path) {
    $this->employee->update(['hotel_id' => $this->hotel->id]);
    $admin = User::factory()->create(['role' => UserRole::ADMIN, 'hotel_id' => $this->hotel->id]);
    $this->actingAs($admin, 'sanctum');
    $response = $this->getJson($path === 'show'
        ? '/api/admin/users/'.$this->employee->id
        : '/api/admin/users?role=receptionist');
    $response->assertOk()
        ->assertDontSee('ForeignSupervisorMarker')
        ->assertDontSee('foreign-supervisor@example.test');
    $prefix = $path === 'show' ? 'data' : 'data.0';
    $response->assertJsonPath($prefix.'.id', $this->employee->id)
        ->assertJsonPath($prefix.'.supervisor', null);
})->with(['show', 'index']);

it('S2 preserves legitimate local supervisor display and search', function () {
    $this->employee->update([
        'hotel_id' => $this->hotel->id, 'supervisor_id' => $this->manager->id,
    ]);
    $otherManager = User::factory()->create([
        'role' => UserRole::MANAGER, 'hotel_id' => $this->hotel->id,
    ]);

    $this->actingAs($otherManager, 'sanctum')
        ->getJson('/api/manager/employees?search='.urlencode($this->manager->name))
        ->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $this->employee->id)
        ->assertJsonPath('data.0.managerName', $this->manager->name);
});
