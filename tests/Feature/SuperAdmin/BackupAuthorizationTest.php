<?php

use App\Enums\UserRole;
use App\Models\User;

it('denies unauthenticated backup access', function () {
    $this->getJson('/api/super_admin/backups')->assertUnauthorized();
    $this->postJson('/api/super_admin/backups/full')->assertUnauthorized();
});

it('denies non-superadmin actors access to system-wide backup routes', function (UserRole $role) {
    $this->actingAs(User::factory()->create(['role' => $role]), 'sanctum');
    $this->getJson('/api/super_admin/backups')->assertForbidden();
    $this->postJson('/api/super_admin/backups/full')->assertForbidden();
})->with([UserRole::ADMIN, UserRole::MANAGER, UserRole::RECEPTIONIST, UserRole::CLIENT]);
