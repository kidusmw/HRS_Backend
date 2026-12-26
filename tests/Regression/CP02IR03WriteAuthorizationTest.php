<?php

use App\Enums\UserRole;
use App\Http\Middleware\EnsureVerifiedAccount;
use App\Http\Middleware\RoleMiddleware;
use App\Models\Hotel;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\HttpFoundation\Response;

/**
 * Deterministically change persisted authority after the genuine role check.
 * No separate database process, timing assumptions or physical lock claim.
 */
function cp02Ir03AfterRoleCheck($test, Closure $change): void
{
    $test->app->instance(RoleMiddleware::class, new class($test->app->make(EnsureVerifiedAccount::class), $change) extends RoleMiddleware
    {
        public function __construct(EnsureVerifiedAccount $account, private readonly Closure $change)
        {
            parent::__construct($account);
        }

        public function handle(Request $request, Closure $next, ...$allowedRoles): Response
        {
            return parent::handle($request, function (Request $request) use ($next): Response {
                ($this->change)($request);

                return $next($request);
            }, ...$allowedRoles);
        }
    });
}

beforeEach(function () {
    Notification::fake();
    $this->hotel = Hotel::factory()->create();
    $this->otherHotel = Hotel::factory()->create();
    $this->admin = User::factory()->create(['role' => UserRole::ADMIN, 'hotel_id' => $this->hotel->id]);
    $this->superadmin = User::factory()->create(['role' => UserRole::SUPERADMIN, 'hotel_id' => null]);
    $this->manager = User::factory()->create(['role' => UserRole::MANAGER, 'hotel_id' => $this->hotel->id]);
});

it('S4 rejects stale hotel administrator authority after role admission', function (string $change) {
    $before = $this->manager->fresh()->getRawOriginal();
    $this->actingAs($this->admin, 'sanctum');
    $entered = false;
    cp02Ir03AfterRoleCheck($this, function (Request $request) use ($change, &$entered) {
        $entered = true;
        $attributes = match ($change) {
            'inactive' => ['active' => false],
            'demoted' => ['role' => UserRole::CLIENT],
            'unverified' => ['email_verified_at' => null],
            'reassigned' => ['hotel_id' => $this->otherHotel->id],
            'unassigned' => ['hotel_id' => null],
        };
        $this->admin->fresh()->update($attributes);
    });
    $response = $this->putJson('/api/admin/users/'.$this->manager->id, ['name' => 'Unauthorized change']);
    expect($entered)->toBeTrue();
    $response->assertForbidden();
    expect($this->manager->fresh()->getRawOriginal())->toBe($before);
    Notification::assertNothingSent();
})->with(['inactive', 'demoted', 'unverified', 'reassigned', 'unassigned']);

it('S4 rejects staff creation and deletion after the administrator is reassigned', function (string $action) {
    $before = $this->manager->fresh()->getRawOriginal();
    $count = User::count();
    $this->actingAs($this->admin, 'sanctum');
    cp02Ir03AfterRoleCheck($this, function () {
        $this->admin->fresh()->update(['hotel_id' => $this->otherHotel->id]);
    });
    $response = $action === 'create'
        ? $this->postJson('/api/admin/users', ['name' => 'Unauthorized staff', 'email' => 'stale-staff@example.test', 'role' => 'manager'])
        : $this->deleteJson('/api/admin/users/'.$this->manager->id);
    $response->assertForbidden();
    expect(User::count())->toBe($count)
        ->and($this->manager->fresh()->getRawOriginal())->toBe($before);
    $this->assertDatabaseMissing('users', ['email' => 'stale-staff@example.test']);
})->with(['create', 'delete']);

it('S4 rejects superadmin mutations after role admission but before persisted deactivation', function (string $action) {
    $before = $this->manager->fresh()->getRawOriginal();
    $auditCount = DB::table('audit_logs')->count();
    $this->actingAs($this->superadmin, 'sanctum');
    cp02Ir03AfterRoleCheck($this, function () {
        $this->superadmin->fresh()->update(['active' => false]);
    });
    $url = '/api/super_admin/users/'.$this->manager->id;
    $response = match ($action) {
        'update' => $this->putJson($url, ['name' => 'Unauthorized change']),
        'deactivate' => $this->patchJson($url.'/deactivate'),
        'activate' => $this->patchJson($url.'/activate'),
        'reset' => $this->postJson($url.'/reset-password'),
        'delete' => $this->deleteJson($url),
    };
    $response->assertForbidden();
    expect($this->manager->fresh()->getRawOriginal())->toBe($before)
        ->and(DB::table('audit_logs')->count())->toBe($auditCount);
    Notification::assertNothingSent();
})->with(['update', 'deactivate', 'activate', 'reset', 'delete']);

it('S4 rejects an already-admitted bearer request after that exact token is revoked', function () {
    $token = $this->admin->createToken('s4-actor');
    $before = $this->manager->fresh()->getRawOriginal();
    $entered = false;
    cp02Ir03AfterRoleCheck($this, function () use ($token, &$entered) {
        $entered = true;
        $token->accessToken->delete();
    });
    $response = $this->withToken($token->plainTextToken)
        ->putJson('/api/admin/users/'.$this->manager->id, ['name' => 'Unauthorized change']);
    expect($entered)->toBeTrue();
    expect($response->status())->toBeIn([401, 403]);
    expect($this->manager->fresh()->getRawOriginal())->toBe($before);
    $this->assertDatabaseMissing('personal_access_tokens', ['id' => $token->accessToken->id]);
});

it('S4 rejects reuse of an existing foreign supervisor during a staff update', function () {
    $staff = User::factory()->create([
        'role' => UserRole::RECEPTIONIST, 'hotel_id' => $this->hotel->id, 'supervisor_id' => $this->manager->id,
    ]);
    $this->manager->update(['hotel_id' => $this->otherHotel->id]);
    $before = $staff->fresh()->getRawOriginal();
    $this->actingAs($this->admin, 'sanctum');
    $this->putJson('/api/admin/users/'.$staff->id, ['name' => 'Unsafe update'])->assertUnprocessable();
    expect($staff->fresh()->getRawOriginal())->toBe($before);
});

it('S4 permits a valid same-hotel administrator and staff supervisor', function () {
    $staff = User::factory()->create([
        'role' => UserRole::RECEPTIONIST, 'hotel_id' => $this->hotel->id, 'supervisor_id' => $this->manager->id,
    ]);
    $this->actingAs($this->admin, 'sanctum');
    cp02Ir03AfterRoleCheck($this, fn () => null);
    $this->putJson('/api/admin/users/'.$staff->id, ['name' => 'Authorized change'])->assertOk();
    expect($staff->fresh()->name)->toBe('Authorized change')
        ->and($staff->fresh()->supervisor_id)->toBe($this->manager->id);
});
