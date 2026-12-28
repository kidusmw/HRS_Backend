<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        DemoSeederGuard::ensureAllowed();

        DB::transaction(function () {
            $this->call([
                SuperAdminSeeder::class,
                SampleDataSeeder::class,
            ]);
        });
    }
}
