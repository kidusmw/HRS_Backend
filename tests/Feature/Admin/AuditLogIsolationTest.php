<?php

use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\User;
use App\Services\AuditLogger;

it('scopes audit log list filters and details to the administrator hotel', function () {
    $hotel = Hotel::factory()->create();
    $foreign = Hotel::factory()->create();
    $admin = User::factory()->create(['hotel_id' => $hotel->id, 'role' => UserRole::ADMIN]);
    $other = User::factory()->create(['hotel_id' => $foreign->id, 'role' => UserRole::ADMIN]);
    $localLog = AuditLogger::log('local.action', $admin, $hotel->id);
    $foreignLog = AuditLogger::log('foreign.action', $other, $foreign->id);
    $systemLog = AuditLogger::log('system.action', $other, null);
    $this->actingAs($admin, 'sanctum');
    $this->getJson('/api/admin/logs')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $localLog->id);
    $this->getJson('/api/admin/logs?action=foreign')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/api/admin/logs/{$localLog->id}")->assertOk()->assertJsonPath('data.id', $localLog->id);
    $this->getJson("/api/admin/logs/{$foreignLog->id}")->assertNotFound();
    $this->getJson("/api/admin/logs/{$systemLog->id}")->assertNotFound();
});
