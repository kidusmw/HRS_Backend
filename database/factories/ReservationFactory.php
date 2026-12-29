<?php

namespace Database\Factories;

use App\Enums\PaymentStatus;
use App\Enums\RoomStatus;
use App\Enums\UserRole;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;
use App\Support\MinorUnits;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Eloquent\Factories\Factory;
use InvalidArgumentException;

/**
 * @extends Factory<Reservation>
 */
class ReservationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $checkIn = now()->startOfDay()->addDays(fake()->numberBetween(0, 30));
        $checkOut = $checkIn->copy()->addDays(fake()->numberBetween(1, 7));

        return [
            'room_id' => Room::factory(),
            'user_id' => User::factory(),
            'check_in' => $checkIn,
            'check_out' => $checkOut,
            'status' => fake()->randomElement(['pending', 'confirmed', 'cancelled', 'checked_out']),
            'guests' => fake()->numberBetween(1, 4),
            'special_requests' => fake()->optional()->sentence(),
        ];
    }

    /**
     * Build a coherent unpaid fixture, not an actual inventory allocation.
     * Explicit later state overrides remain available for negative tests.
     */
    public function quoted(Room $room, User $client, string $arrival, string $departure, int $guests, string $status = 'pending'): static
    {
        $room = $room->exists ? $room->fresh() : null;
        $client = $client->exists ? $client->fresh() : null;

        if ($room === null || $client === null || $client->role !== UserRole::CLIENT || $client->hotel_id !== null
            || $room->status !== RoomStatus::AVAILABLE || $guests < 1 || $guests > $room->capacity
            || ! in_array($status, ['pending', 'confirmed'], true)) {
            throw new InvalidArgumentException('Invalid room, client, capacity or reservation status for a quoted fixture.');
        }

        $checkIn = $this->calendarDate($arrival);
        $checkOut = $this->calendarDate($departure);
        if ($checkOut <= $checkIn) {
            throw new InvalidArgumentException('A quoted fixture requires a positive stay duration.');
        }

        $rate = MinorUnits::parse($room->price);
        $nights = (int) $checkIn->diff($checkOut)->days;
        if ($rate === null || $rate <= 0 || $rate > intdiv(9999999999, $nights)) {
            throw new InvalidArgumentException('The fixture quote is outside the supported monetary range.');
        }

        $total = $rate * $nights;

        return $this->state([
            'room_id' => $room->getKey(),
            'user_id' => $client->getKey(),
            'check_in' => $arrival,
            'check_out' => $departure,
            'guests' => $guests,
            'status' => $status,
            'total_amount' => sprintf('%d.%02d', intdiv($total, 100), $total % 100),
            'payment_status' => PaymentStatus::PENDING,
            'is_walk_in' => false,
            'special_requests' => null,
        ]);
    }

    private function calendarDate(string $date): DateTimeImmutable
    {
        if (! preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $date, $parts)
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw new InvalidArgumentException('Invalid fixture calendar date.');
        }

        return new DateTimeImmutable($date, new DateTimeZone('UTC'));
    }
}
