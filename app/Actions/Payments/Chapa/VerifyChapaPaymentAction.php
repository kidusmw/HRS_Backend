<?php

namespace App\Actions\Payments\Chapa;

use App\DTO\Payments\Chapa\VerifyChapaPaymentResponseDto;
use App\Enums\PaymentMethod;
use App\Enums\PaymentTransactionStatus;
use App\Exceptions\Payments\ChapaVerificationFailedException;
use App\Models\Payment;
use App\Services\Chapa\ChapaClient;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;

class VerifyChapaPaymentAction
{
    public function __construct(
        private ChapaClient $chapaClient
    ) {}

    /**
     * @throws ChapaVerificationFailedException
     */
    public function execute(string $txRef): VerifyChapaPaymentResponseDto
    {
        $verificationResponse = $this->chapaClient->verifyPayment($txRef);

        return DB::transaction(function () use ($verificationResponse, $txRef) {
            $payments = Payment::where('transaction_reference', $txRef)
                ->orderBy('id')
                ->lockForUpdate()
                ->limit(2)
                ->get();

            if ($payments->isEmpty()) {
                abort(404);
            }

            $payment = $payments->first();
            if ($payments->count() !== 1 || $payment->method !== PaymentMethod::CHAPA) {
                $this->rejectVerification();
            }

            $chapaStatus = strtolower($verificationResponse->chapaStatus);
            $newStatus = match ($chapaStatus) {
                'success', 'successful', 'completed' => PaymentTransactionStatus::COMPLETED,
                'failed', 'cancelled' => PaymentTransactionStatus::FAILED,
                default => PaymentTransactionStatus::PENDING,
            };

            if ($newStatus === PaymentTransactionStatus::COMPLETED) {
                $data = $verificationResponse->raw['data'] ?? null;
                if (! is_array($data)
                    || ($data['tx_ref'] ?? null) !== $payment->transaction_reference
                    || ! is_string($data['currency'] ?? null)
                    || strtoupper($data['currency']) !== strtoupper($payment->currency)
                    || ($amount = $this->minorUnits($data['amount'] ?? null)) === null
                    || $amount <= 0
                    || $amount !== $this->minorUnits($payment->amount)) {
                    $this->rejectVerification();
                }
            }

            // Do not rewrite a captured or refunded payment from a later observation.
            if (in_array($payment->status, [
                PaymentTransactionStatus::PAID,
                PaymentTransactionStatus::COMPLETED,
                PaymentTransactionStatus::REFUNDED,
            ], true)) {
                return $verificationResponse;
            }

            $payment->meta = array_merge($payment->meta ?? [], [
                'chapa_verification' => $verificationResponse->raw,
                'verified_at' => now()->toIso8601String(),
            ]);

            // Until capture and fulfillment share one transition, the webhook owns
            // intent-only success. Recording COMPLETED here would suppress fulfillment.
            if ($newStatus === PaymentTransactionStatus::COMPLETED && ! $payment->reservation_id) {
                $payment->save();

                return $verificationResponse;
            }

            $payment->status = $newStatus;
            if ($newStatus === PaymentTransactionStatus::COMPLETED) {
                $payment->paid_at ??= now();
            }

            $payment->save();
            $payment->reservation?->calculatePaymentStatus();

            return $verificationResponse;
        });
    }

    private function rejectVerification(): never
    {
        throw new HttpResponseException(response()->json([
            'message' => 'Payment verification does not match the recorded transaction.',
        ], 422));
    }

    /**
     * Payments are decimal(10, 2). Reject values outside that format instead
     * of rounding a provider amount into equality.
     */
    private function minorUnits(mixed $amount): ?int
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
