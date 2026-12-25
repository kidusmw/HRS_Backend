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

            $intent = $payment->reservation_intent_id === null
                ? null
                : $payment->reservationIntent()->lockForUpdate()->first();

            if (! ChapaSettlementRules::matches($payment, $intent, $verificationResponse)) {
                $this->rejectVerification();
            }

            if (ChapaSettlementRules::settled($payment)) {
                return $verificationResponse;
            }

            // Serialize distinct payments contributing to one reservation.
            // Acquire before writing payment status; same order as refund.
            $reservation = $payment->reservation()->lockForUpdate()->first();

            $newStatus = ChapaSettlementRules::status($verificationResponse, PaymentTransactionStatus::COMPLETED);

            if ($newStatus === PaymentTransactionStatus::COMPLETED) {
                ChapaSettlementRules::recordCapture(
                    $payment,
                    $intent,
                    $verificationResponse,
                    $intent && ! $payment->reservation_id ? PaymentTransactionStatus::PAID : $newStatus,
                );
            } else {
                $payment->status = $newStatus;
                $payment->meta = array_merge($payment->meta ?? [], [
                    'chapa_verification' => $verificationResponse->raw,
                    'verified_at' => now()->toIso8601String(),
                ]);
                $payment->save();
            }

            $reservation?->calculatePaymentStatus();

            return $verificationResponse;
        });
    }

    private function rejectVerification(): never
    {
        throw new HttpResponseException(response()->json([
            'message' => 'Payment verification does not match the recorded transaction.',
        ], 422));
    }
}
