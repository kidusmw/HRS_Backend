<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Hotel;
use App\Models\HotelSetting;
use App\Models\Room;
use App\Models\User;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->actor = User::factory()->create(['role' => UserRole::SUPERADMIN]);
    $this->hotel = Hotel::factory()->create();
    $this->other = Hotel::factory()->create();
    $this->admin = User::factory()->create(['role' => UserRole::ADMIN, 'hotel_id' => $this->hotel->id]);
    $this->hotel->update(['primary_admin_id' => $this->admin->id]);
    $this->withToken($this->actor->createToken('cp05-relationships')->plainTextToken);
    $this->snapshot = fn () => collect(['hotels', 'users', 'audit_logs'])
        ->mapWithKeys(fn ($table) => [$table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all()])
        ->all();
});

it('T10 prevents implicit cross-hotel primary administrator assignment', function (string $operation) {
    $before = ($this->snapshot)();
    $response = $operation === 'create'
        ? $this->postJson('/api/super_admin/hotels', [
            'name' => 'New Hotel', 'city' => 'Addis Ababa', 'country' => 'Ethiopia',
            'phone' => '+251711000091', 'timezone' => 'Africa/Addis_Ababa',
            'primary_admin_id' => $this->admin->id,
        ])
        : $this->putJson('/api/super_admin/hotels/'.$this->other->id, [
            'name' => 'Changed Hotel', 'primary_admin_id' => $this->admin->id,
        ]);
    expect(($this->snapshot)())->toBe($before);
    $response->assertUnprocessable();
})->with(['create', 'update']);

it('T10 assigns an unassigned administrator and preserves same-hotel updates', function () {
    $candidate = User::factory()->create(['role' => UserRole::ADMIN, 'hotel_id' => null]);
    $this->putJson('/api/super_admin/hotels/'.$this->other->id, ['primary_admin_id' => $candidate->id])->assertOk();
    expect($candidate->fresh()->hotel_id)->toBe($this->other->id)
        ->and($this->other->fresh()->primary_admin_id)->toBe($candidate->id);
    $this->putJson('/api/super_admin/hotels/'.$this->hotel->id, ['primary_admin_id' => $this->admin->id, 'name' => 'Renamed Hotel'])->assertOk();
    expect($this->admin->fresh()->hotel_id)->toBe($this->hotel->id)
        ->and($this->hotel->fresh()->primary_admin_id)->toBe($this->admin->id);
});

it('T10 restores assignment and hotel state after required audit fails', function () {
    $candidate = User::factory()->create(['role' => UserRole::ADMIN, 'hotel_id' => null]);
    $before = ($this->snapshot)();
    $reached = false;
    AuditLog::creating(function (AuditLog $log) use (&$reached, $candidate) {
        if ($log->action === 'hotel.updated') {
            $reached = $candidate->fresh()->hotel_id === $this->hotel->id
                && $this->hotel->fresh()->primary_admin_id === $candidate->id;
            throw new RuntimeException('Synthetic assignment audit failure');
        }
    });
    $this->putJson('/api/super_admin/hotels/'.$this->hotel->id, ['primary_admin_id' => $candidate->id])->assertServerError();
    expect($reached)->toBeTrue()->and(($this->snapshot)())->toBe($before);
});

it('S05 T12 deletes unused hotel with coherent staff assignments and retained deletion audit', function () {
    $manager = User::factory()->create(['role' => UserRole::MANAGER, 'hotel_id' => $this->hotel->id]);
    $staff = User::factory()->create(['role' => UserRole::RECEPTIONIST, 'hotel_id' => $this->hotel->id, 'supervisor_id' => $manager->id]);
    $room = Room::factory()->create(['hotel_id' => $this->hotel->id]);
    HotelSetting::setValue($this->hotel->id, 'check_in_time', '14:00');

    $this->deleteJson('/api/super_admin/hotels/'.$this->hotel->id)->assertOk();

    $this->assertModelMissing($this->hotel);
    $this->assertModelMissing($room);
    $this->assertDatabaseMissing('hotel_settings', ['hotel_id' => $this->hotel->id]);
    expect($staff->fresh()->hotel_id)->toBeNull()
        ->and($staff->fresh()->supervisor_id)->toBeNull()
        ->and($manager->fresh()->hotel_id)->toBeNull()
        ->and($this->admin->fresh()->hotel_id)->toBeNull();
    $audit = AuditLog::where('action', 'hotel.deleted')->sole();
    expect($audit->hotel_id)->toBeNull()->and($audit->meta['hotel_id'])->toBe($this->hotel->id);
});
