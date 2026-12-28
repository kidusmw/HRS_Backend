<?php

use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::preventStrayRequests();
    $this->travelTo(now()->startOfSecond()->subDays(3));
    $this->hotel = Hotel::factory()->create();
});

it('S08 reports the latest recorded successful login rather than account creation or an unrelated audit event', function (string $role, string $endpoint) {
    $staff = User::factory()->create(['role' => UserRole::MANAGER, 'hotel_id' => $this->hotel->id]);
    $neverLoggedIn = User::factory()->create(['role' => UserRole::MANAGER, 'hotel_id' => $this->hotel->id]);
    $actor = User::factory()->create([
        'role' => UserRole::from($role),
        'hotel_id' => $role === 'admin' ? $this->hotel->id : null,
    ]);

    $this->travel(1)->day();
    $this->postJson('/api/login', ['email' => $staff->email, 'password' => 'password'])->assertOk();
    $this->travel(1)->day();
    $this->postJson('/api/login', ['email' => $staff->email, 'password' => 'password'])->assertOk();
    $lastLogin = now()->toIso8601String();
    $this->travel(1)->hour();
    AuditLogger::log('user.updated', $staff, $this->hotel->id);
    AuditLogger::log('user.updated', $neverLoggedIn, $this->hotel->id);
    $this->postJson('/api/login', ['email' => $staff->email, 'password' => 'wrong'])->assertUnauthorized();

    auth()->forgetGuards();
    $this->withToken($actor->createToken('reporting')->plainTextToken);
    $this->getJson($endpoint.'/'.$staff->id)->assertOk()
        ->assertJsonPath('data.lastActiveAt', $lastLogin);
    $this->getJson($endpoint.'/'.$neverLoggedIn->id)->assertOk()
        ->assertJsonPath('data.lastActiveAt', null);

    $response = $this->getJson($endpoint.'?per_page=15')->assertOk();
    $users = collect($response->json('data'))->keyBy('id');
    expect($users[$staff->id]['lastActiveAt'])->toBe($lastLogin)
        ->and($users[$neverLoggedIn->id]['lastActiveAt'])->toBeNull();
    Http::assertNothingSent();
})->with([
    ['admin', '/api/admin/users'],
    ['superadmin', '/api/super_admin/users'],
]);

it('S08 returns explicit unknown for an account with no recorded successful login', function () {
    $actor = User::factory()->create(['role' => UserRole::SUPERADMIN]);
    $target = User::factory()->create();
    $this->withToken($actor->createToken('reporting')->plainTextToken)
        ->getJson('/api/super_admin/users/'.$target->id)->assertOk()
        ->assertJsonStructure(['data' => ['lastActiveAt']])
        ->assertJsonPath('data.lastActiveAt', null);
    Http::assertNothingSent();
});

it('T11 preserves required and unique hotel phone validation at the API boundary', function () {
    $actor = User::factory()->create(['role' => UserRole::SUPERADMIN]);
    $this->withToken($actor->createToken('reporting')->plainTextToken);
    $payload = ['name' => 'Phone control hotel', 'city' => 'Addis Ababa', 'country' => 'Ethiopia', 'timezone' => 'UTC'];
    $this->postJson('/api/super_admin/hotels', $payload)
        ->assertUnprocessable()->assertJsonValidationErrors('phone');
    $this->postJson('/api/super_admin/hotels', $payload + ['phone' => $this->hotel->phone])
        ->assertUnprocessable()->assertJsonValidationErrors('phone');
    $this->putJson('/api/super_admin/hotels/'.$this->hotel->id, ['phone' => null])
        ->assertUnprocessable()->assertJsonValidationErrors('phone');
    expect($this->hotel->fresh()->phone)->toBe($this->hotel->phone);
    Http::assertNothingSent();
});

it('T11 preserves the physical unique hotel phone index on the selected test engine', function () {
    $other = Hotel::factory()->create();
    expect(fn () => DB::table('hotels')->where('id', $other->id)
        ->update(['phone' => $this->hotel->phone]))->toThrow(QueryException::class);
});
