<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class SuperAdminSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        DemoSeederGuard::ensureAllowed();

        // Create super admin if it doesn't exist
        $user = User::firstOrCreate(
            ['email' => 'superadmin@example.com'],
            [
                'name' => 'Super Admin',
                'email' => 'superadmin@example.com',
                'phone_number' => '+251913584756',
                'password' => Hash::make('password'),
                'role' => UserRole::SUPERADMIN,
                'active' => true,
                'email_verified_at' => now(),
            ]
        );

        if ($user->role !== UserRole::SUPERADMIN || $user->hotel_id !== null || $user->phone_number !== '+251913584756') {
            throw new RuntimeException('Demo super administrator identity conflicts with an existing account.');
        }

        $this->command?->info('Local demo super administrator seed completed.');
    }
}
