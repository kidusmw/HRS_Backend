<?php

namespace Database\Factories;

use App\Enums\UserRole;
use App\Models\Hotel;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'role' => UserRole::CLIENT,
            'active' => true,
            'hotel_id' => null,
        ];
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    public function client(): static
    {
        return $this->state(['role' => UserRole::CLIENT, 'hotel_id' => null, 'supervisor_id' => null]);
    }

    public function superadmin(): static
    {
        return $this->state(['role' => UserRole::SUPERADMIN, 'hotel_id' => null, 'supervisor_id' => null]);
    }

    public function admin(Hotel $hotel): static
    {
        return $this->tenantRole($hotel, UserRole::ADMIN);
    }

    public function manager(Hotel $hotel): static
    {
        return $this->tenantRole($hotel, UserRole::MANAGER);
    }

    public function receptionist(Hotel $hotel): static
    {
        return $this->tenantRole($hotel, UserRole::RECEPTIONIST);
    }

    public function inactive(): static
    {
        return $this->state(['active' => false]);
    }

    public function localIdentity(string $phone): static
    {
        if (! preg_match('/\A\+[1-9][0-9]{7,14}\z/', $phone)) {
            throw new InvalidArgumentException('A local test identity requires an E.164 phone number.');
        }

        return $this->state([
            'phone_number' => $phone,
            'password' => static::$password ??= Hash::make('password'),
        ]);
    }

    private function tenantRole(Hotel $hotel, UserRole $role): static
    {
        if (! $hotel->exists || $hotel->getKey() === null) {
            throw new InvalidArgumentException('A tenant role requires a persisted hotel.');
        }

        return $this->state(['role' => $role, 'hotel_id' => $hotel->getKey(), 'supervisor_id' => null]);
    }
}
