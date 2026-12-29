<?php

namespace Database\Factories;

use App\Models\Reservation;
use App\Models\ReservationIntent;
use App\Models\Room;
use App\Models\User;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Eloquent\Factories\Factory;
use InvalidArgumentException;

/**
 * @extends Factory<ReservationIntent>
 */
class ReservationIntentFactory extends Factory
{
    public function definition(): array
    {
        // Supply the required ownership, dates and quote through a named state.
        return [
            'currency' => Reservation::CURRENCY,
            'status' => 'pending',
            'expires_at' => now()->addHours(24),
        ];
    }

    public function quoted(Room $room, User $client, string $arrival, string $departure): static
    {
        return $this->state(function () use ($room, $client, $arrival, $departure) {
            $room = $room->exists ? $room->fresh() : null;

            if ($room === null) {
                throw new InvalidArgumentException('An intent fixture requires a persisted room.');
            }

            // Reuse the validated fixture quote without creating a reservation.
            $quote = Reservation::factory()->quoted($room, $client, $arrival, $departure, 1)->raw();
            if ($arrival < now()->toDateString()) {
                throw new InvalidArgumentException('An intent fixture cannot start before today.');
            }

            $start = new DateTimeImmutable($arrival, new DateTimeZone('UTC'));
            $end = new DateTimeImmutable($departure, new DateTimeZone('UTC'));

            return [
                'user_id' => $quote['user_id'],
                'hotel_id' => $room->hotel_id,
                'room_type' => $room->type,
                'check_in' => $arrival,
                'check_out' => $departure,
                'nights' => (int) $start->diff($end)->days,
                'total_amount' => $quote['total_amount'],
                'currency' => Reservation::CURRENCY,
                'status' => 'pending',
                'expires_at' => now()->addHours(24),
            ];
        });
    }

    public function expired(): static
    {
        return $this->state(fn () => [
            'status' => 'expired',
            'expires_at' => now()->subMinute(),
        ]);
    }
}
