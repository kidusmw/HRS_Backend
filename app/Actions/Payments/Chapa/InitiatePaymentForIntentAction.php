<?php

namespace App\Actions\Payments\Chapa;

use App\DTO\Payments\Chapa\CreatePaymentForIntentDto;
use App\DTO\Payments\Chapa\InitiateChapaPaymentRequestDto;
use App\DTO\Payments\Chapa\InitiateChapaPaymentResponseDto;
use App\Enums\PaymentMethod;
use App\Enums\PaymentTransactionStatus;
use App\Exceptions\Payments\ChapaRequestFailedException;
use App\Models\Payment;
use App\Models\ReservationIntent;
use App\Services\Chapa\ChapaClient;
use Illuminate\Support\Facades\DB;

class InitiatePaymentForIntentAction
{
    public function __construct(
        private ChapaClient $chapaClient
    ) {}

    public function execute(CreatePaymentForIntentDto $dto): InitiateChapaPaymentResponseDto
    {
        // Serialize checkout claims on the intent. Do not lock existing payment
        // rows here: settlement acquires payment then intent, in that order.
        $prepared = DB::transaction(function () use ($dto) {
            $intent = ReservationIntent::query()->lockForUpdate()->findOrFail($dto->reservationIntentId);

            if ($intent->status !== 'pending') {
                throw new ChapaRequestFailedException('Reservation intent is not pending');
            }
            if (! $intent->expires_at || now()->greaterThanOrEqualTo($intent->expires_at)) {
                throw new ChapaRequestFailedException('Reservation intent has expired');
            }

            $amount = ChapaSettlementRules::minorUnits($dto->amount);
            if ($amount === null || $amount <= 0
                || $amount !== ChapaSettlementRules::minorUnits($intent->total_amount)
                || $dto->currency !== $intent->currency
                || trim($dto->txRef) === '' || strlen($dto->txRef) > 255) {
                throw new ChapaRequestFailedException('Checkout does not match reservation intent');
            }

            $fingerprint = hash('sha256', json_encode([
                $intent->id, $dto->txRef, $amount, $dto->currency,
                $dto->callbackUrl, $dto->returnUrl,
            ], JSON_THROW_ON_ERROR));

            // The intent lock serializes new claims for this intent. Existing
            // references are immutable; the unique DB index guards other intents.
            $existing = $intent->payments()->get();
            if ($existing->isNotEmpty()) {
                $payment = $existing->first();
                $response = $payment->meta['chapa_init_response'] ?? null;
                if ($existing->count() === 1
                    && $payment->transaction_reference === $dto->txRef
                    && $payment->method === PaymentMethod::CHAPA
                    && $payment->reservation_id === null
                    && in_array($payment->status, [PaymentTransactionStatus::INITIATED, PaymentTransactionStatus::PENDING], true)
                    && ($payment->meta['init_state'] ?? null) === 'ready'
                    && ($payment->meta['init_fingerprint'] ?? null) === $fingerprint
                    && is_array($response)
                    && is_string($response['checkout_url'] ?? null)
                    && $response['checkout_url'] !== ''
                    && is_string($response['status'] ?? null)) {
                    return new InitiateChapaPaymentResponseDto(
                        checkoutUrl: $response['checkout_url'],
                        txRef: $payment->transaction_reference,
                        status: $response['status'],
                    );
                }

                throw new ChapaRequestFailedException('Existing checkout requires reconciliation');
            }

            if (Payment::where('transaction_reference', $dto->txRef)->exists()) {
                throw new ChapaRequestFailedException('Transaction reference is already in use');
            }

            $fullName = trim((string) ($intent->user->name ?? ''));
            $parts = preg_split('/\s+/', $fullName === '' ? 'Customer' : $fullName, 2);

            $request = new InitiateChapaPaymentRequestDto(
                txRef: $dto->txRef,
                amount: (float) $intent->total_amount,
                currency: $intent->currency,
                customerPhone: $intent->user->phone_number,
                customerEmail: $intent->user->email,
                customerFirstName: $parts[0] ?? 'Customer',
                customerLastName: $parts[1] ?? 'Customer',
                callbackUrl: $dto->callbackUrl,
                returnUrl: $dto->returnUrl,
            );

            $payment = Payment::create([
                'reservation_intent_id' => $intent->id,
                'amount' => $intent->total_amount,
                'currency' => $intent->currency,
                'method' => PaymentMethod::CHAPA,
                'status' => PaymentTransactionStatus::INITIATED,
                'transaction_reference' => $dto->txRef,
                'meta' => [
                    'created_at' => now()->toIso8601String(),
                    'init_state' => 'in_flight',
                    'init_fingerprint' => $fingerprint,
                ],
            ]);

            return [$payment->id, $request];
        });

        if ($prepared instanceof InitiateChapaPaymentResponseDto) {
            return $prepared;
        }

        [$paymentId, $request] = $prepared;

        // No provider call inside the correlation transaction. A process exit
        // or ambiguous response leaves the committed in_flight claim intact.
        try {
            $response = $this->chapaClient->initiatePayment($request);
            if ($response->txRef !== $request->txRef || trim($response->checkoutUrl) === '') {
                throw new ChapaRequestFailedException('Provider checkout response does not match the request');
            }
        } catch (ChapaRequestFailedException $exception) {
            DB::transaction(function () use ($paymentId) {
                $payment = Payment::query()->lockForUpdate()->findOrFail($paymentId);
                $payment->meta = array_merge($payment->meta ?? [], ['init_state' => 'uncertain']);
                $payment->save();
            });

            throw $exception;
        }

        // Reload rather than overwrite a capture that arrived during HTTP I/O.
        $usable = DB::transaction(function () use ($paymentId, $response) {
            $payment = Payment::query()->lockForUpdate()->findOrFail($paymentId);
            $intent = $payment->reservationIntent()->lockForUpdate()->first();
            $payment->meta = array_merge($payment->meta ?? [], [
                'init_state' => 'ready',
                'chapa_init_response' => [
                    'checkout_url' => $response->checkoutUrl,
                    'status' => $response->status,
                ],
            ]);
            $payment->save();

            return $intent && $intent->status === 'pending'
                && $intent->expires_at && now()->lessThan($intent->expires_at)
                && $payment->reservation_id === null
                && in_array($payment->status, [PaymentTransactionStatus::INITIATED, PaymentTransactionStatus::PENDING], true);
        });

        if (! $usable) {
            throw new ChapaRequestFailedException('Checkout is no longer available; payment evidence retained');
        }

        return $response;
    }
}
