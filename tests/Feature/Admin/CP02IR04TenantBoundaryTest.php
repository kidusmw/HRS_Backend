<?php

use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\NotificationRead;
use App\Models\Reservation;
use App\Models\ReservationOverride;
use App\Models\Room;
use App\Models\User;
use App\Services\AuditLogger;

beforeEach(function () {
    $this->hotel = Hotel::factory()->create();
    $this->foreign = Hotel::factory()->create();
    $this->manager = User::factory()->create(['hotel_id' => $this->hotel->id, 'role' => UserRole::MANAGER]);
    $this->admin = User::factory()->create(['hotel_id' => $this->hotel->id, 'role' => UserRole::ADMIN]);
});

it('FINAL-01 preserves a historical override without disclosing the transferred manager profile', function () {
    $former = User::factory()->create(['hotel_id' => $this->hotel->id, 'role' => UserRole::MANAGER]);
    $reservation = Reservation::factory()->create(['room_id' => Room::factory()->create(['hotel_id' => $this->hotel->id])->id]);
    $override = ReservationOverride::create(['reservation_id' => $reservation->id, 'manager_id' => $former->id, 'new_status' => 'cancelled', 'note' => 'Historical override']);
    $before = $override->fresh()->getRawOriginal();
    $former->update(['hotel_id' => $this->foreign->id, 'name' => 'Transferred Manager Marker', 'email' => 'foreign-manager@example.test', 'phone_number' => '+251711998877']);

    $response = $this->withToken($this->manager->createToken('manager')->plainTextToken)
        ->getJson('/api/manager/overrides?booking_id='.$reservation->id)
        ->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $override->id)
        ->assertJsonPath('data.0.manager', null)
        ->assertJsonPath('data.0.note', 'Historical override');
    foreach (['Transferred Manager Marker', 'foreign-manager@example.test', '+251711998877'] as $marker) {
        expect($response->getContent())->not->toContain($marker);
    }
    expect($override->fresh()->getRawOriginal())->toBe($before);
});

it('FINAL-01 exposes only a minimal current local manager identity', function () {
    $reservation = Reservation::factory()->create(['room_id' => Room::factory()->create(['hotel_id' => $this->hotel->id])->id]);
    $override = ReservationOverride::create(['reservation_id' => $reservation->id, 'manager_id' => $this->manager->id, 'new_status' => 'confirmed']);
    $response = $this->actingAs($this->manager, 'sanctum')->getJson('/api/manager/overrides')->assertOk()
        ->assertJsonPath('data.0.id', $override->id);
    expect($response->json('data.0.manager'))->toEqual(['id' => $this->manager->id, 'name' => $this->manager->name]);
});

it('FINAL-01 preserves historical booking activity but hides a former receptionist live identity and name-search matches', function (string $destination) {
    $former = User::factory()->create(['hotel_id' => $this->hotel->id, 'role' => UserRole::RECEPTIONIST]);
    $log = AuditLogger::log('reservation.created', $former, $this->hotel->id, ['reservation_id' => 321]);
    $before = $log->fresh()->getRawOriginal();
    $former->update(['hotel_id' => $destination === 'foreign' ? $this->foreign->id : null, 'name' => 'Transferred Receptionist Marker', 'email' => 'foreign-receptionist@example.test']);
    $this->actingAs($this->manager, 'sanctum');
    $response = $this->getJson('/api/manager/activities?booking_id=321')
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $log->id)
        ->assertJsonPath('data.0.receptionist', null)->assertJsonPath('data.0.reservation_id', 321);
    expect($response->getContent())->not->toContain('Transferred Receptionist Marker')
        ->not->toContain('foreign-receptionist@example.test');
    $this->getJson('/api/manager/activities?receptionist_name=Transferred%20Receptionist%20Marker')
        ->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.total', 0);
    expect($log->fresh()->getRawOriginal())->toBe($before);
})->with(['foreign', 'unassigned']);

it('FINAL-01 keeps legitimate local receptionist identity and matching name search', function () {
    $local = User::factory()->create(['hotel_id' => $this->hotel->id, 'role' => UserRole::RECEPTIONIST, 'name' => 'Local Receptionist Marker']);
    $log = AuditLogger::log('reservation.created', $local, $this->hotel->id, ['reservation_id' => 322]);
    AuditLogger::log('reservation.created', $this->manager, $this->hotel->id, ['reservation_id' => 322]);
    $this->actingAs($this->manager, 'sanctum')->getJson('/api/manager/activities?receptionist_name=Local%20Receptionist%20Marker')
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $log->id)
        ->assertJsonPath('data.0.receptionist.id', $local->id)
        ->assertJsonPath('data.0.receptionist.name', $local->name)
        ->assertJsonPath('data.0.receptionist.email', $local->email);
});

it('FINAL-01 preserves historical admin audit rows without disclosing a foreign current actor name', function (string $view) {
    $former = User::factory()->create(['hotel_id' => $this->hotel->id, 'role' => UserRole::MANAGER]);
    $log = AuditLogger::log('reservation.confirmed', $former, $this->hotel->id, ['reservation_id' => 323]);
    $before = $log->fresh()->getRawOriginal();
    $former->update(['hotel_id' => $this->foreign->id, 'name' => 'Foreign Audit Actor Marker']);
    $this->actingAs($this->admin, 'sanctum');
    $url = '/api/admin/logs'.($view === 'detail' ? '/'.$log->id : '?userId='.$former->id);
    $prefix = $view === 'detail' ? 'data' : 'data.0';
    $response = $this->getJson($url)->assertOk()->assertJsonPath($prefix.'.id', $log->id)
        ->assertJsonPath($prefix.'.userId', $former->id)
        ->assertJsonPath($prefix.'.userName', 'Unavailable');
    expect($response->getContent())->not->toContain('Foreign Audit Actor Marker');
    expect($log->fresh()->getRawOriginal())->toBe($before);
})->with(['list', 'detail']);

it('FINAL-02 rejects unassigned administrator global acknowledgement before inserting any read', function () {
    $unassigned = User::factory()->create(['hotel_id' => null, 'role' => UserRole::ADMIN]);
    $superadmin = User::factory()->create(['hotel_id' => null, 'role' => UserRole::SUPERADMIN]);
    $log = AuditLogger::log('user.password_reset', $superadmin, null, ['user_id' => $this->manager->id]);
    $before = $log->fresh()->getRawOriginal();
    $this->withToken($unassigned->createToken('unassigned')->plainTextToken)
        ->patchJson('/api/admin/notifications/'.$log->id.'/read')->assertForbidden();
    $this->assertDatabaseCount('notification_reads', 0);
    expect($log->fresh()->getRawOriginal())->toBe($before);
});

it('FINAL-02 rejects acknowledgement of a local event outside the notification action set', function () {
    $log = AuditLogger::log('reservation.confirmed', $this->manager, $this->hotel->id, ['reservation_id' => 324]);
    $this->actingAs($this->admin, 'sanctum')->patchJson('/api/admin/notifications/'.$log->id.'/read')->assertNotFound();
    $this->assertDatabaseCount('notification_reads', 0);
});

it('FINAL-02 preserves legitimate repeated local acknowledgement and denies foreign or global events', function () {
    $local = AuditLogger::log('user.created', $this->admin, $this->hotel->id, ['user_name' => 'Local staff']);
    $foreign = AuditLogger::log('user.created', $this->admin, $this->foreign->id);
    $global = AuditLogger::log('user.created', $this->admin, null);
    $this->actingAs($this->admin, 'sanctum');
    $this->patchJson('/api/admin/notifications/'.$foreign->id.'/read')->assertNotFound();
    $this->patchJson('/api/admin/notifications/'.$global->id.'/read')->assertNotFound();
    $this->patchJson('/api/admin/notifications/'.$local->id.'/read')->assertOk();
    $this->patchJson('/api/admin/notifications/'.$local->id.'/read')->assertOk();
    expect(NotificationRead::count())->toBe(1);
    $this->assertDatabaseHas('notification_reads', ['user_id' => $this->admin->id, 'audit_log_id' => $local->id]);
    $this->getJson('/api/admin/notifications')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'read');
});
