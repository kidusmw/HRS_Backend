<?php

use App\Enums\UserRole;
use App\Http\Middleware\EnsureCurrentWriteAuthority;
use App\Models\Hotel;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\HttpFoundation\Response;

function cp02Ir03AfterFreshWriteCheck(Closure $change): void
{
    $original = app()->make(EnsureCurrentWriteAuthority::class);
    app()->instance(EnsureCurrentWriteAuthority::class, new class($original, $change)
    {
        public function __construct(
            private readonly EnsureCurrentWriteAuthority $original,
            private readonly Closure $change,
        ) {}

        public function handle(Request $request, Closure $next): Response
        {
            return $this->original->handle($request, function (Request $request) use ($next): Response {
                ($this->change)($request);

                return $next($request);
            });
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

it('S4 rechecks authority inside staff write transaction even after fresh route admission', function () {
    $before = $this->manager->fresh()->getRawOriginal();
    $this->actingAs($this->admin, 'sanctum');
    $entered = false;
    cp02Ir03AfterFreshWriteCheck(function () use (&$entered) {
        $entered = true;
        $this->admin->fresh()->update(['hotel_id' => $this->otherHotel->id]);
    });
    $this->putJson('/api/admin/users/'.$this->manager->id, ['name' => 'Unauthorized late change'])->assertForbidden();
    expect($entered)->toBeTrue()
        ->and($this->manager->fresh()->getRawOriginal())->toBe($before);
});

it('S4 denies a late-revoked bearer inside the staff write transaction', function () {
    $token = $this->admin->createToken('late-revocation');
    $before = $this->manager->fresh()->getRawOriginal();
    cp02Ir03AfterFreshWriteCheck(fn () => $token->accessToken->delete());
    $this->withToken($token->plainTextToken)
        ->putJson('/api/admin/users/'.$this->manager->id, ['name' => 'Unauthorized late change'])->assertUnauthorized();
    expect($this->manager->fresh()->getRawOriginal())->toBe($before);
    $this->assertDatabaseMissing('personal_access_tokens', ['id' => $token->accessToken->id]);
});

it('S4 rechecks superadmin authority at hotel and user write transaction boundaries', function (string $action) {
    $before = $this->hotel->fresh()->getRawOriginal();
    $users = User::count();
    $hotels = Hotel::count();
    $audits = DB::table('audit_logs')->count();
    $this->actingAs($this->superadmin, 'sanctum');
    cp02Ir03AfterFreshWriteCheck(fn () => $this->superadmin->fresh()->update(['active' => false]));
    $response = match ($action) {
        'hotel create' => $this->postJson('/api/super_admin/hotels', [
            'name' => 'Unauthorized Hotel', 'city' => 'Addis Ababa', 'country' => 'Ethiopia',
            'phone' => '+251711000098',
            'timezone' => 'Africa/Addis_Ababa',
        ]),
        'hotel update' => $this->putJson('/api/super_admin/hotels/'.$this->hotel->id, ['name' => 'Unauthorized hotel']),
        'user create' => $this->postJson('/api/super_admin/users', [
            'name' => 'Unauthorized Admin', 'email' => 'late-admin@example.test',
            'password' => 'synthetic-password', 'phone_number' => '+251711000099',
            'role' => 'admin', 'hotel_id' => $this->hotel->id,
        ]),
    };
    $response->assertForbidden();
    expect($this->hotel->fresh()->getRawOriginal())->toBe($before)
        ->and(User::count())->toBe($users)
        ->and(Hotel::count())->toBe($hotels)
        ->and(DB::table('audit_logs')->count())->toBe($audits);
})->with(['hotel create', 'hotel update', 'user create']);

it('S4 requires explicit reassignment before a current manager leaves the supervised staff', function (string $operation) {
    $staff = User::factory()->create([
        'role' => UserRole::RECEPTIONIST, 'hotel_id' => $this->hotel->id, 'supervisor_id' => $this->manager->id,
    ]);
    $before = $this->manager->fresh()->getRawOriginal();
    $this->actingAs($operation === 'superadmin move' ? $this->superadmin : $this->admin, 'sanctum');
    $response = match ($operation) {
        'admin demote' => $this->putJson('/api/admin/users/'.$this->manager->id, [
            'role' => 'receptionist', 'supervisor_id' => User::factory()->create([
                'role' => UserRole::MANAGER, 'hotel_id' => $this->hotel->id,
            ])->id,
        ]),
        'admin delete' => $this->deleteJson('/api/admin/users/'.$this->manager->id),
        'superadmin move' => $this->putJson('/api/super_admin/users/'.$this->manager->id, ['hotel_id' => $this->otherHotel->id]),
    };
    $response->assertUnprocessable();
    expect($this->manager->fresh()->getRawOriginal())->toBe($before)
        ->and($staff->fresh()->supervisor_id)->toBe($this->manager->id);
})->with(['admin demote', 'admin delete', 'superadmin move']);
