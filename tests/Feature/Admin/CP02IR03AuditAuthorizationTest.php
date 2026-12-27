<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Hotel;
use App\Models\User;

beforeEach(function () {
    $this->hotel = Hotel::factory()->create();
    $this->foreignHotel = Hotel::factory()->create();
    $this->admin = User::factory()->create([
        'role' => UserRole::ADMIN, 'hotel_id' => $this->hotel->id,
    ]);
    $this->superadmin = User::factory()->create([
        'role' => UserRole::SUPERADMIN, 'hotel_id' => null,
    ]);
    $this->staff = User::factory()->create([
        'role' => UserRole::MANAGER, 'hotel_id' => $this->hotel->id,
    ]);
    $this->makeLog = fn (User $actor, ?int $hotelId, array $meta = []) => AuditLog::create([
        'user_id' => $actor->id,
        'hotel_id' => $hotelId,
        'timestamp' => now(),
        'action' => 'user.updated',
        'meta' => $meta,
    ]);
});

it('S3 denies direct access to the same-hotel superadmin record excluded from the admin list', function () {
    $excluded = ($this->makeLog)($this->superadmin, $this->hotel->id, [
        'changes' => ['password' => 'S3-SYNTHETIC-HISTORICAL-PASSWORD'],
    ]);
    $visible = ($this->makeLog)($this->staff, $this->hotel->id, [
        'changes' => ['name' => 'Local change'],
    ]);

    $this->actingAs($this->admin, 'sanctum');
    $this->getJson('/api/admin/logs')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $visible->id);
    $this->getJson('/api/admin/logs?userId='.$this->superadmin->id)
        ->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/admin/logs/'.$excluded->id)->assertNotFound()
        ->assertDontSee('S3-SYNTHETIC-HISTORICAL-PASSWORD');
    $this->getJson('/api/admin/logs/'.$visible->id)->assertOk()
        ->assertJsonPath('data.id', $visible->id);
    $this->assertDatabaseCount('audit_logs', 2);
});

it('S3 suppresses historical credential metadata without losing legitimate audit evidence', function (string $role, string $view) {
    $markers = [
        'S3-SYNTHETIC-PASSWORD', 'S3-SYNTHETIC-HASH', 'S3-SYNTHETIC-REMEMBER',
        'S3-SYNTHETIC-RESET', 'S3-SYNTHETIC-ACCESS', 'S3-SYNTHETIC-OLD',
        'S3-SYNTHETIC-NEW', 'S3-SYNTHETIC-NESTED',
    ];
    $log = ($this->makeLog)($this->staff, $this->hotel->id, [
        'user_id' => $this->staff->id,
        'password' => $markers[0],
        'password_hash' => $markers[1],
        'remember_token' => $markers[2],
        'reset_token' => $markers[3],
        'access_token' => $markers[4],
        'old_values' => ['password' => $markers[5]],
        'new_values' => ['password' => $markers[6]],
        'changes' => [
            'name' => 'Safe renamed staff',
            'email' => 'safe@example.test',
            'password' => $markers[0],
            'remember_token' => $markers[2],
            'credentials' => ['token' => $markers[7]],
        ],
    ]);
    $snapshot = $log->fresh()->getRawOriginal();
    $this->actingAs($role === 'admin' ? $this->admin : $this->superadmin, 'sanctum');
    $url = $role === 'admin' ? '/api/admin/logs' : '/api/super_admin/logs';
    $response = $this->getJson($view === 'show' ? $url.'/'.$log->id : $url)
        ->assertOk();
    $prefix = $view === 'show' ? 'data' : 'data.0';
    $response->assertJsonPath($prefix.'.id', $log->id)
        ->assertJsonPath($prefix.'.meta.user_id', $this->staff->id)
        ->assertJsonPath($prefix.'.meta.changes.name', 'Safe renamed staff')
        ->assertJsonPath($prefix.'.meta.changes.email', 'safe@example.test');

    foreach ($markers as $marker) {
        $response->assertDontSee($marker);
    }
    foreach (['password', 'password_hash', 'remember_token', 'reset_token', 'access_token',
        'old_values.password', 'new_values.password', 'changes.password',
        'changes.remember_token', 'changes.credentials.token'] as $path) {
        $response->assertJsonMissingPath($prefix.'.meta.'.$path);
    }
    expect($log->fresh()->getRawOriginal())->toBe($snapshot);
    $this->assertDatabaseCount('audit_logs', 1);
})->with(['admin', 'superadmin'])->with(['index', 'show']);

it('S3 retains foreign and global audit denial for hotel administrators', function () {
    $foreign = ($this->makeLog)($this->staff, $this->foreignHotel->id);
    $global = ($this->makeLog)($this->staff, null);
    $this->actingAs($this->admin, 'sanctum');
    $this->getJson('/api/admin/logs')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/admin/logs/'.$foreign->id)->assertNotFound();
    $this->getJson('/api/admin/logs/'.$global->id)->assertNotFound();
    $this->assertDatabaseCount('audit_logs', 2);
});

it('S3 preserves superadmin audit access across hotels with non-credential evidence', function () {
    $log = ($this->makeLog)($this->superadmin, $this->foreignHotel->id, [
        'user_id' => $this->staff->id, 'changes' => ['name' => 'Safe change'],
    ]);
    $this->actingAs($this->superadmin, 'sanctum');
    $this->getJson('/api/super_admin/logs/'.$log->id)->assertOk()
        ->assertJsonPath('data.id', $log->id)
        ->assertJsonPath('data.meta.changes.name', 'Safe change');
});
