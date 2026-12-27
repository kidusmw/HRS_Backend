<?php

use App\Support\AuditMetadata;

it('projects legacy user update aliases and drops malformed nested values in allowed fields', function () {
    $meta = [
        'user_id' => 42,
        'changes' => ['name' => ['password' => 'synthetic-nested'], 'active' => false, 'hotel_id' => null],
        'old_values' => ['email' => 'old@example.test', 'password' => 'synthetic-old'],
        'new_values' => ['email' => 'new@example.test', 'password' => 'synthetic-new'],
    ];

    expect(AuditMetadata::forResponse('User Updated', $meta))->toBe([
        'user_id' => 42,
        'changes' => ['active' => false, 'hotel_id' => null],
        'old_values' => ['email' => 'old@example.test'],
        'new_values' => ['email' => 'new@example.test'],
    ]);
});

it('retains non-credential operational fields while removing recognized nested credential keys', function () {
    $meta = [
        'reservation_id' => 42,
        'changes' => ['status' => 'confirmed', 'accessToken' => 'synthetic-access'],
        'events' => [['room_id' => 8, 'API-Key' => 'synthetic-key']],
    ];

    expect(AuditMetadata::forResponse('reservation.updated', $meta))->toBe([
        'reservation_id' => 42,
        'changes' => ['status' => 'confirmed'],
        'events' => [['room_id' => 8]],
    ]);
});

it('preserves null metadata and projects password recovery events to non-credential fields', function () {
    expect(AuditMetadata::forResponse('user.login', null))->toBeNull()
        ->and(AuditMetadata::forResponse('user.password_reset', [
            'user_id' => 42, 'user_email' => 'staff@example.test', 'reset_token' => 'synthetic-reset',
        ]))->toBe(['user_id' => 42, 'user_email' => 'staff@example.test']);
});
