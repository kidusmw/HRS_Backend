<?php

use App\Enums\UserRole;
use App\Models\Alert;
use App\Models\Hotel;
use App\Models\User;
use App\Services\AuditLogger;

beforeEach(function () {
    $this->hotel = Hotel::factory()->create();
    $this->foreign = Hotel::factory()->create();
    $this->manager = User::factory()->create(['hotel_id' => $this->hotel->id, 'role' => UserRole::MANAGER]);
    $this->actingAs($this->manager, 'sanctum');
});

it('lists only matching local alerts', function () {
    $attrs = ['type' => 'booking', 'severity' => 'high', 'message' => 'Synthetic alert', 'status' => 'open'];
    $local = Alert::create($attrs + ['hotel_id' => $this->hotel->id]);
    Alert::create(array_replace($attrs, ['hotel_id' => $this->hotel->id, 'status' => 'closed']));
    Alert::create($attrs + ['hotel_id' => $this->foreign->id]);
    $this->getJson('/api/manager/alerts?status=open&severity=high')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $local->id);
});

it('lists only local receptionist reservation activity', function () {
    $local = User::factory()->create(['hotel_id' => $this->hotel->id, 'role' => UserRole::RECEPTIONIST]);
    $other = User::factory()->create(['hotel_id' => $this->foreign->id, 'role' => UserRole::RECEPTIONIST]);
    $log = AuditLogger::log('reservation.created', $local, $this->hotel->id, ['reservation_id' => 123]);
    AuditLogger::log('reservation.created', $other, $this->foreign->id, ['reservation_id' => 123]);
    AuditLogger::log('reservation.created', $this->manager, $this->hotel->id, ['reservation_id' => 123]);
    AuditLogger::log('user.login', $local, $this->hotel->id);
    $this->getJson('/api/manager/activities')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $log->id)->assertJsonPath('data.0.reservation_id', 123);
});
