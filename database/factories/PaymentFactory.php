<?php

namespace Database\Factories;

use App\Enums\PaymentMethod;
use App\Enums\PaymentTransactionStatus;
use App\Enums\UserRole;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\ReservationIntent;
use App\Models\User;
use App\Support\MinorUnits;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * @extends Factory<Payment>
 */
class PaymentFactory extends Factory
{
    public function definition(): array
    {
        // No implicit owner or amount: choose an explicit financial fixture state.
        return [
            'currency' => Reservation::CURRENCY,
            'method' => PaymentMethod::CHAPA,
            'status' => PaymentTransactionStatus::INITIATED,
            'transaction_reference' => 'fixture-'.Str::uuid()->toString(),
            'reservation_id' => null,
            'reservation_intent_id' => null,
            'collected_by' => null,
            'paid_at' => null,
            'meta' => ['fixture' => true],
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (Payment $payment) {
            if ($payment->reservation_id === null && $payment->reservation_intent_id === null) {
                throw new InvalidArgumentException('A payment fixture requires an explicit owner.');
            }
        });
    }

    public function initiatedForIntent(ReservationIntent $intent): static
    {
        return $this->state(function () use ($intent) {
            $intent = $intent->exists ? $intent->fresh() : null;
            $amount = $intent ? MinorUnits::parse($intent->total_amount) : null;

            if ($intent === null || $intent->status !== 'pending' || $intent->expires_at === null
                || now()->greaterThanOrEqualTo($intent->expires_at) || $intent->currency !== Reservation::CURRENCY
                || $amount === null || $amount <= 0 || $intent->payments()->exists()) {
                throw new InvalidArgumentException('An initiated fixture requires an eligible unpaid intent.');
            }

            return [
                'reservation_id' => null,
                'reservation_intent_id' => $intent->getKey(),
                'amount' => $intent->total_amount,
                'currency' => $intent->currency,
                'method' => PaymentMethod::CHAPA,
                'status' => PaymentTransactionStatus::INITIATED,
                'collected_by' => null,
                'paid_at' => null,
                'meta' => ['fixture' => true],
            ];
        });
    }

    public function collectedForReservation(Reservation $reservation, User $collector, string $amount): static
    {
        return $this->state(function () use ($reservation, $collector, $amount) {
            $reservation = $reservation->exists ? $reservation->fresh() : null;
            $collector = $collector->exists ? $collector->fresh() : null;
            $minor = MinorUnits::parse($amount);
            $total = $reservation ? MinorUnits::parse($reservation->total_amount) : null;
            $hotelId = $reservation?->room?->hotel_id;

            if ($reservation === null || $collector === null || $hotelId === null
                || $collector->role !== UserRole::RECEPTIONIST || ! $collector->active
                || $collector->hotel_id !== $hotelId
                || $minor === null || $minor <= 0 || $total === null || $total <= 0
                || $minor > $total - $reservation->capturedMinorUnits()) {
                throw new InvalidArgumentException('Invalid collector or amount for a cash payment fixture.');
            }

            return [
                'reservation_id' => $reservation->getKey(),
                'reservation_intent_id' => null,
                'amount' => sprintf('%d.%02d', intdiv($minor, 100), $minor % 100),
                'currency' => Reservation::CURRENCY,
                'method' => PaymentMethod::CASH,
                'status' => PaymentTransactionStatus::PAID,
                'collected_by' => $collector->getKey(),
                'paid_at' => now(),
                'meta' => ['fixture' => true],
            ];
        });
    }
}
