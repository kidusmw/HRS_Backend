<?php

namespace App\Actions\Payments\Chapa;

use App\DTO\Payments\Chapa\VerifyChapaPaymentResponseDto;
use App\Enums\PaymentMethod;
use App\Enums\PaymentTransactionStatus;
use App\Models\Payment;
use App\Models\ReservationIntent;

final class ChapaSettlementRules
{
    public static function status(VerifyChapaPaymentResponseDto $verification, PaymentTransactionStatus $successStatus): PaymentTransactionStatus
    {
        return match (strtolower($verification->chapaStatus)) {
            'success', 'successful', 'completed' => $successStatus,
            'failed', 'cancelled' => PaymentTransactionStatus::FAILED,
            default => PaymentTransactionStatus::PENDING,
        };
    }

    public static function settled(Payment $payment): bool
    {
        return in_array($payment->status, [
            PaymentTransactionStatus::PAID,
            PaymentTransactionStatus::COMPLETED,
            PaymentTransactionStatus::REFUNDED,
        ], true);
    }

    public static function matches(Payment $payment, ?ReservationIntent $intent, VerifyChapaPaymentResponseDto $verification): bool
    {
        $data = $verification->raw['data'] ?? null;
        if ($payment->method !== PaymentMethod::CHAPA
            || $verification->txRef !== $payment->transaction_reference
            || ! is_array($data)
            || ($data['tx_ref'] ?? null) !== $payment->transaction_reference
            || ! is_string($data['currency'] ?? null)
            || strtoupper($data['currency']) !== strtoupper($payment->currency)
            || ($amount = self::minorUnits($data['amount'] ?? null)) === null
            || $amount <= 0
            || $amount !== self::minorUnits($payment->amount)) {
            return false;
        }

        if ($payment->reservation_intent_id === null) {
            return $intent === null;
        }

        return $intent !== null
            && $intent->id === $payment->reservation_intent_id
            && strtoupper($data['currency']) === strtoupper($intent->currency)
            && $amount === self::minorUnits($intent->total_amount);
    }

    /**
     * Caller holds the payment and, where applicable, intent row locks.
     * Capture does not establish that a reservation has been fulfilled.
     */
    public static function recordCapture(Payment $payment, ?ReservationIntent $intent, VerifyChapaPaymentResponseDto $verification, PaymentTransactionStatus $status, array $extra = []): void
    {
        $payment->status = $status;
        $payment->paid_at ??= now();
        $payment->meta = array_merge($payment->meta ?? [], $extra, [
            'chapa_verification' => $verification->raw,
            'verified_at' => now()->toIso8601String(),
        ]);

        if ($intent && ! $payment->reservation_id) {
            $blocked = $intent->status === 'confirmed' || $intent->status === 'expired'
                || $intent->payments()->whereNotNull('reservation_id')->exists();
            $payment->meta = array_merge($payment->meta, [
                'fulfillment_state' => $blocked ? 'reconciliation_required' : 'pending',
            ]);
            if ($blocked) {
                self::requireReconciliation($payment, 'intent_not_fulfillable');

                return;
            }
        }

        $payment->save();
    }

    public static function awaitsFulfillment(Payment $payment): bool
    {
        return in_array($payment->status, [
            PaymentTransactionStatus::PAID,
            PaymentTransactionStatus::COMPLETED,
        ], true)
            && $payment->paid_at !== null
            && $payment->reservation_id === null
            && $payment->reservation_intent_id !== null
            && ($payment->meta['fulfillment_state'] ?? null) === 'pending';
    }

    public static function requireReconciliation(Payment $payment, string $reason): void
    {
        $payment->meta = array_merge($payment->meta ?? [], [
            'fulfillment_state' => 'reconciliation_required',
            'reconciliation_reason' => $reason,
        ]);
        $payment->save();
    }

    /**
     * Payments are decimal(10, 2). Reject excess precision instead of rounding.
     */
    private static function minorUnits(mixed $amount): ?int
    {
        if (! is_string($amount) && ! is_int($amount) && ! is_float($amount)) {
            return null;
        }

        if (! preg_match('/\A([0-9]{1,8})(?:\.([0-9]{1,2}))?\z/', (string) $amount, $parts)) {
            return null;
        }

        return (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
    }
}
