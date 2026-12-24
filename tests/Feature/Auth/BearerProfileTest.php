<?php

use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;

it('returns only the authenticated bearer profile without credentials', function () {
    $user = User::factory()->create();
    $token = $user->createToken('profile')->plainTextToken;
    $this->withToken($token)->getJson('/api/profile')->assertOk()
        ->assertJsonPath('data.id', $user->id)
        ->assertJsonPath('data.email', $user->email)
        ->assertJsonMissingPath('data.password')->assertJsonMissingPath('data.remember_token');
});

it('requires authentication for profile reads and writes', function () {
    $this->getJson('/api/profile')->assertUnauthorized();
    $this->putJson('/api/profile', ['name' => 'No access'])->assertUnauthorized();
});

it('updates allowed profile fields without accepting role or hotel changes', function () {
    $user = User::factory()->create();
    $hotel = Hotel::factory()->create();
    $token = $user->createToken('profile')->plainTextToken;
    $this->withToken($token)->putJson('/api/profile', ['name' => 'Updated name', 'role' => 'superadmin',
        'hotel_id' => $hotel->id, 'active' => false])->assertOk()->assertJsonPath('data.name', 'Updated name');
    $fresh = $user->fresh();
    expect($fresh->name)->toBe('Updated name')->and($fresh->role)->toBe(UserRole::CLIENT)
        ->and($fresh->hotel_id)->toBeNull()->and($fresh->active)->toBeTrue();
});

it('logs out only the current bearer token and rejects subsequent use', function () {
    $user = User::factory()->create();
    $first = $user->createToken('first')->plainTextToken;
    $second = $user->createToken('second')->plainTextToken;
    $this->withToken($first)->postJson('/api/logout')->assertOk();
    expect(PersonalAccessToken::findToken($first))->toBeNull()
        ->and(PersonalAccessToken::findToken($second))->not->toBeNull();
    Auth::forgetGuards();
    $this->withToken($first)->getJson('/api/profile')->assertUnauthorized();
    Auth::forgetGuards();
    $this->withToken($second)->getJson('/api/profile')->assertOk()->assertJsonPath('data.id', $user->id);
});
