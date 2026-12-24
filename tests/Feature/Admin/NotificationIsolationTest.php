<?php

use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\NotificationRead;
use App\Models\User;
use App\Services\AuditLogger;

it('keeps notification reads scoped to each actor and hotel', function (string $role) {
    $hotel = Hotel::factory()->create();
    $foreign = Hotel::factory()->create();
    $actor = User::factory()->create(['hotel_id' => $hotel->id, 'role' => UserRole::from($role)]);
    $peer = User::factory()->create(['hotel_id' => $hotel->id, 'role' => UserRole::from($role)]);
    $other = User::factory()->create(['hotel_id' => $foreign->id, 'role' => UserRole::from($role)]);
    $local = AuditLogger::log('user.created', $actor, $hotel->id, ['user_name' => 'Local staff']);
    $remote = AuditLogger::log('user.created', $other, $foreign->id, ['user_name' => 'Foreign staff']);
    $url = "/api/$role/notifications";
    $this->actingAs($actor, 'sanctum')->getJson($url)->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $local->id)->assertJsonPath('data.0.status', 'unread');
    $this->patchJson("$url/{$remote->id}/read")->assertNotFound();
    $this->patchJson("$url/{$local->id}/read")->assertOk();
    $this->patchJson("$url/{$local->id}/read")->assertOk();
    expect(NotificationRead::count())->toBe(1);
    $this->getJson($url)->assertOk()->assertJsonPath('data.0.status', 'read');
    $this->actingAs($peer, 'sanctum')->getJson($url)->assertOk()->assertJsonPath('data.0.status', 'unread');
})->with(['admin', 'manager']);
