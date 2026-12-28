<?php

use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SampleDataSeeder;
use Database\Seeders\SuperAdminSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

it('CP08 demo root seed rejects unrelated business data and rolls back superadmin creation', function () {
    $hotel = Hotel::factory()->create();
    $before = $hotel->fresh()->getRawOriginal();

    expect(fn () => Artisan::call('db:seed', ['--class' => DatabaseSeeder::class, '--force' => true]))
        ->toThrow(RuntimeException::class, 'Demo fixtures require an empty demo database or a complete existing demo fixture set.');

    expect(User::count())->toBe(0)
        ->and(Hotel::count())->toBe(1)
        ->and($hotel->fresh()->getRawOriginal())->toBe($before)
        ->and(Room::count())->toBe(0)
        ->and(Reservation::count())->toBe(0)
        ->and(Payment::count())->toBe(0);
});

it('CP08 direct superadmin seed rejects an existing nonprivileged identity without promoting it', function () {
    $user = User::factory()->create([
        'email' => 'superadmin@example.com',
        'phone_number' => '+251913584756',
        'role' => UserRole::CLIENT,
    ]);
    $before = $user->fresh()->getRawOriginal();

    expect(fn () => Artisan::call('db:seed', ['--class' => SuperAdminSeeder::class, '--force' => true]))
        ->toThrow(RuntimeException::class, 'Demo super administrator identity conflicts with an existing account.');

    expect(User::count())->toBe(1)
        ->and($user->fresh()->getRawOriginal())->toBe($before)
        ->and($user->fresh()->role)->toBe(UserRole::CLIENT);
});

it('CP08 direct sample seed refuses a partial fixture set without modifying existing data', function () {
    $hotel = Hotel::factory()->create([
        'email' => 'grand@stayfinder.example.test',
        'phone' => '+251900000101',
    ]);
    $before = $hotel->fresh()->getRawOriginal();

    expect(fn () => Artisan::call('db:seed', ['--class' => SampleDataSeeder::class, '--force' => true]))
        ->toThrow(RuntimeException::class, 'Demo fixtures require an empty demo database or a complete existing demo fixture set.');

    expect(Hotel::count())->toBe(1)
        ->and($hotel->fresh()->getRawOriginal())->toBe($before)
        ->and(User::count())->toBe(0)
        ->and(Room::count())->toBe(0)
        ->and(Reservation::count())->toBe(0);
});

it('CP08 demo root seed rolls back all fixture writes when a room insert fails', function () {
    Room::creating(function () {
        throw new RuntimeException('Injected room fixture failure.');
    });

    expect(fn () => Artisan::call('db:seed', ['--class' => DatabaseSeeder::class, '--force' => true]))
        ->toThrow(RuntimeException::class, 'Injected room fixture failure.');

    foreach (['users', 'hotels', 'rooms', 'reservations', 'payments'] as $table) {
        expect(DB::table($table)->count())->toBe(0);
    }
});

it('CP08 demo root seed does not print the stored hash or plaintext credential and keeps tenant links', function () {
    expect(Artisan::call('db:seed', ['--class' => DatabaseSeeder::class, '--force' => true]))->toBe(0);
    $output = Artisan::output();
    $superadmin = User::where('role', UserRole::SUPERADMIN->value)->sole();

    expect(Hash::check('password', $superadmin->password))->toBeTrue()
        ->and($output)->not->toContain('password')
        ->and($output)->not->toContain($superadmin->password);

    foreach (User::where('role', UserRole::ADMIN->value)->get() as $admin) {
        expect($admin->hotel->primary_admin_id)->toBe($admin->id)
            ->and($output)->not->toContain($admin->password);
    }
    expect(User::where('role', UserRole::CLIENT->value)->sole()->hotel_id)->toBeNull();
});
