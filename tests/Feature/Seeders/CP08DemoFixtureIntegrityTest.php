<?php

use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

it('CP08 F01 guards the direct user factory seeder outside approved environments', function (string $environment) {
    $before = User::count();
    $previous = app()->environment();
    app()->instance('env', $environment);

    try {
        expect(fn () => Artisan::call('db:seed', ['--class' => UserSeeder::class, '--force' => true]))
            ->toThrow(RuntimeException::class, 'Demo seeding is restricted to local and testing environments.');
    } finally {
        app()->instance('env', $previous);
    }

    expect(User::count())->toBe($before);
})->with(['production', 'staging']);

it('CP08 F02 seeds complete valid demo data with current schema through Artisan', function () {
    $this->travelTo(now()->setDate(2026, 1, 10)->startOfDay());

    expect(Artisan::call('db:seed', ['--class' => DatabaseSeeder::class, '--force' => true]))->toBe(0);

    expect(Hotel::count())->toBe(3)
        ->and(Room::count())->toBe(30)
        ->and(User::where('role', UserRole::SUPERADMIN->value)->count())->toBe(1)
        ->and(User::where('role', UserRole::ADMIN->value)->count())->toBe(2)
        ->and(User::where('role', UserRole::CLIENT->value)->count())->toBe(1)
        ->and(User::whereNull('phone_number')->count())->toBe(0)
        ->and(Reservation::count())->toBe(1)
        ->and(Payment::count())->toBe(0);

    foreach (Hotel::all() as $hotel) {
        expect($hotel->city)->not->toBeEmpty()
            ->and($hotel->country)->not->toBeEmpty()
            ->and($hotel->rooms()->count())->toBe(10);
    }

    $reservation = Reservation::with('room', 'user')->sole();
    expect($reservation->room->capacity)->toBeGreaterThanOrEqual($reservation->guests)
        ->and($reservation->check_out->gt($reservation->check_in))->toBeTrue()
        ->and($reservation->user->role)->toBe(UserRole::CLIENT)
        ->and($reservation->total_amount)->toBe(number_format((float) $reservation->room->price * $reservation->check_in->diffInDays($reservation->check_out), 2, '.', ''))
        ->and($reservation->payment_status->value)->toBe('pending');
});

it('CP08 F02 repeating the demo seed preserves existing records including credentials and quotes', function () {
    $this->travelTo(now()->setDate(2026, 1, 10)->startOfDay());
    expect(Artisan::call('db:seed', ['--class' => DatabaseSeeder::class, '--force' => true]))->toBe(0);

    $tables = ['users', 'hotels', 'rooms', 'reservations', 'payments'];
    $snapshot = fn () => array_map(fn ($table) => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(), $tables);
    $before = $snapshot();

    $this->travel(1)->days();
    expect(Artisan::call('db:seed', ['--class' => DatabaseSeeder::class, '--force' => true]))->toBe(0)
        ->and($snapshot())->toBe($before);
});
