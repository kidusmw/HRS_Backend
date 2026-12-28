<?php

use App\Models\Hotel;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SampleDataSeeder;
use Database\Seeders\SuperAdminSeeder;
use Illuminate\Support\Facades\Artisan;

it('CP08 F01 rejects demo seed entrypoints outside local and testing before any fixture write', function (string $environment, string $seeder) {
    $beforeUsers = User::count();
    $beforeHotels = Hotel::count();
    $previous = app()->environment();
    app()->instance('env', $environment);

    try {
        expect(fn () => Artisan::call('db:seed', ['--class' => $seeder, '--force' => true]))
            ->toThrow(RuntimeException::class, 'Demo seeding is restricted to local and testing environments.');
    } finally {
        app()->instance('env', $previous);
    }

    expect(User::count())->toBe($beforeUsers)
        ->and(Hotel::count())->toBe($beforeHotels);
})->with(['production', 'staging'])->with([
    DatabaseSeeder::class,
    SuperAdminSeeder::class,
    SampleDataSeeder::class,
]);
