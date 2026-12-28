<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        DemoSeederGuard::ensureAllowed();

        $this->call([
            SuperAdminSeeder::class,
            SampleDataSeeder::class,
        ]);
    }
}
