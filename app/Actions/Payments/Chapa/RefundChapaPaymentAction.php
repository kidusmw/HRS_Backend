<?php

namespace App\Actions\Payments\Chapa;

use App\DTO\Payments\Chapa\RefundChapaPaymentRequestDto;
use App\DTO\Payments\Chapa\VerifyChapaPaymentResponseDto;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionStatus;
use App\Exceptions\Payments\ChapaRequestFailedException;
use App\Exceptions\Payments\PaymentNotCompletedException;
use App\Exceptions\Payments\PaymentRefundWindowExpiredException;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\ReservationIntent;
use App\Services\Chapa\ChapaClient;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RefundChapaPaymentAction
{
    public function __construct(
        private ChapaClient $chapaClient
    ) {}

    /**
     * A new claim may initiate exactly one provider POST. A known refund ID
     * allows read-only recovery; an unknown outcome never authorizes retry.
     */
    public function execute(RefundChapaPaymentRequestDto $dto): void
    {
        [$claim, $initiate] = DB::transaction(function () use ($dto) {
            $payment = Payment::query()->lockForUpdate()->find($dto->paymentId);
            if (! $payment) {
                $this->notFound();
            }
            [$intent, $reservation] = $this->lockedLinks($payment);
            if (! $this->ownedBy($payment, $intent, $reservation, $dto->actorId)) {
                $this->notFound();
            }

            if ($payment->method !== PaymentMethod::CHAPA || ! in_array($payment->status, [
                PaymentTransactionStatus::PAID, PaymentTransactionStatus::COMPLETED,
            ], true)) {
                throw new PaymentNotCompletedException();
            }

            $claim = $payment->meta['refund_claim'] ?? null;
            if ($claim !== null) {
                if (! is_array($claim) || ($claim['actor_id'] ?? null) !== $dto->actorId
                    || ($claim['reason'] ?? null) !== $dto->reason
                    || ! $this->samePayment($payment, $claim)
                    || ! in_array($claim['state'] ?? null, ['accepted', 'initiated', 'processing', 'verification_required'], true)
                    || ! $this->validReference($claim['provider_refund_id'] ?? null)) {
                    throw new PaymentNotCompletedException();
                }

                // The 24-hour window governs initiation, not recovery of an
                // already accepted financial operation.
                return [$claim, false];
            }

            if (! $payment->paid_at || now()->isAfter($payment->paid_at->copy()->addHours(24))) {
                throw new PaymentRefundWindowExpiredException();
            }

            $raw = $payment->meta['chapa_verification'] ?? null;
            $data = is_array($raw) ? ($raw['data'] ?? null) : null;
            $providerReference = is_array($data) ? ($data['reference'] ?? null) : null;
            if (! is_array($data) || ! is_string($data['status'] ?? null)
                || ! $this->validReference($providerReference)
                || ! ChapaSettlementRules::matches($payment, $intent, new VerifyChapaPaymentResponseDto($payment->transaction_reference, $data['status'], $raw))
                || ChapaSettlementRules::status(new VerifyChapaPaymentResponseDto($payment->transaction_reference, $data['status'], $raw), PaymentTransactionStatus::PAID) !== PaymentTransactionStatus::PAID) {
                throw new ChapaRequestFailedException('Verified provider payment reference required; reconcile payment first');
            }

            $claim = [
                'state' => 'in_flight',
                'merchant_reference' => 'HRS-RF-'.Str::uuid()->toString(),
                'actor_id' => $dto->actorId,
                'reason' => $dto->reason,
                'payment_reference' => $payment->transaction_reference,
                'provider_payment_reference' => $providerReference,
                'amount' => $payment->amount,
                'currency' => $payment->currency,
                'reservation_id' => $payment->reservation_id,
                'reservation_intent_id' => $payment->reservation_intent_id,
                'claimed_at' => now()->toIso8601String(),
            ];
            // A pending refund must prevent automatic fulfillment of the same
            // unlinked capture until its financial outcome is reconciled.
            $this->saveClaim($payment, $claim);

            return [$claim, true];
        });

        if ($initiate) {
            try {
                $raw = $this->chapaClient->refund($claim['provider_payment_reference'], $claim['reason'], $claim['amount'], $claim['merchant_reference']);
            } catch (ChapaRequestFailedException $e) {
                $this->recordInitiation($dto->paymentId, $claim, $e->response, null);
                throw $e;
            }

            $data = $raw['data'] ?? null;
            $refundId = is_array($data) ? ($data['ref_id'] ?? null) : null;
            // POST may supply only the ID. If correlation fields are supplied,
            // do not adopt an ID from an explicitly inconsistent response.
            $accepted = ($raw['status'] ?? null) === 'success'
                && $this->validReference($refundId)
                && $this->matchesOptionalInitiationFields($data, $claim);
            $this->recordInitiation($dto->paymentId, $claim, $raw, $accepted ? $refundId : null);
            if (! $accepted) {
                throw new ChapaRequestFailedException('Refund initiation outcome requires reconciliation');
            }
            $claim['provider_refund_id'] = $refundId;
        }

        $raw = $this->chapaClient->verifyRefund($claim['provider_refund_id']);
        $completed = DB::transaction(function () use ($dto, $claim, $raw) {
            $payment = Payment::query()->lockForUpdate()->findOrFail($dto->paymentId);
            [$intent, $reservation] = $this->lockedLinks($payment);
            $current = $payment->meta['refund_claim'] ?? null;
            if (! is_array($current) || ($current['merchant_reference'] ?? null) !== $claim['merchant_reference']
                || ($current['provider_refund_id'] ?? null) !== $claim['provider_refund_id']) {
                throw new ChapaRequestFailedException('Refund claim changed; reconcile manually');
            }
            if ($payment->status === PaymentTransactionStatus::REFUNDED && ($current['state'] ?? null) === 'refunded') {
                return true; // A concurrent verifier already committed the terminal result.
            }

            $current['verification'] = $raw;
            $data = $raw['data'] ?? null;
            if (! $this->samePayment($payment, $current) || ! $this->verifiedRefundMatches($raw, $current)) {
                $current['state'] = 'verification_required';
                $this->saveClaim($payment, $current);

                return false;
            }

            $status = $data['status'];
            if (($current['state'] ?? null) === 'reversed') {
                // Reversal is terminal for this attempt; contradictory later
                // evidence requires an operator rather than automatic mutation.
                $this->saveClaim($payment, $current);

                return false;
            }
            $current['state'] = $status;
            if ($status !== 'refunded') {
                $this->saveClaim($payment, $current);

                return false;
            }

            $payment->status = PaymentTransactionStatus::REFUNDED;
            $payment->meta = array_merge($payment->meta ?? [], [
                'refunded_at' => now()->toIso8601String(),
                'refund_reason' => $current['reason'],
            ]);
            if (! $payment->reservation_id && $payment->reservation_intent_id) {
                $payment->meta = array_merge($payment->meta, ['fulfillment_state' => 'refunded']);
            }
            // Once verified, preserve the refund even if ownership/linkage
            // changed after the authorized POST; do not mutate unrelated links.
            $sameLinks = $payment->reservation_id === $current['reservation_id']
                && $payment->reservation_intent_id === $current['reservation_intent_id']
                && $this->ownedBy($payment, $intent, $reservation, $current['actor_id']);
            if (! $sameLinks) {
                $current['aggregate_reconciliation_required'] = true;
            }
            $this->saveClaim($payment, $current);
            if ($sameLinks) {
                if ($reservation) {
                    if ($reservation->payments()->whereIn('status', ['paid', 'completed'])->exists()) {
                        // CP03-F will consolidate currency-aware aggregation.
                        $reservation->calculatePaymentStatus();
                    } else {
                        $reservation->payment_status = PaymentStatus::REFUNDED;
                        $reservation->save();
                    }
                }
                if ($intent && ! $intent->payments()->whereIn('status', ['paid', 'completed'])->exists()) {
                    $intent->status = 'failed';
                    $intent->save();
                }
            }

            return true;
        });

        if (! $completed) {
            throw new ChapaRequestFailedException('Refund not confirmed; reconciliation required');
        }
    }

    private function lockedLinks(Payment $payment): array
    {
        // Same lock order as capture and fulfillment.
        return [
            $payment->reservationIntent()->lockForUpdate()->first(),
            $payment->reservation()->lockForUpdate()->first(),
        ];
    }

    private function ownedBy(Payment $payment, ?ReservationIntent $intent, ?Reservation $reservation, int $actor): bool
    {
        return ($payment->reservation_id !== null || $payment->reservation_intent_id !== null)
            && ($payment->reservation_id === null || $reservation?->user_id === $actor)
            && ($payment->reservation_intent_id === null || $intent?->user_id === $actor);
    }

    private function notFound(): never
    {
        throw new HttpResponseException(response()->json(['message' => 'Payment not found'], 404));
    }

    private function saveClaim(Payment $payment, array $claim): void
    {
        $payment->meta = array_merge($payment->meta ?? [], ['refund_claim' => $claim]);
        $payment->save();
    }

    private function recordInitiation(int $id, array $claim, array $raw, ?string $refundId): void
    {
        DB::transaction(function () use ($id, $claim, $raw, $refundId) {
            $payment = Payment::query()->lockForUpdate()->findOrFail($id);
            $current = $payment->meta['refund_claim'] ?? null;
            if (! is_array($current) || ($current['merchant_reference'] ?? null) !== $claim['merchant_reference']
                || ($current['state'] ?? null) !== 'in_flight') {
                throw new ChapaRequestFailedException('Refund claim changed; reconcile manually');
            }

            $current['initiation'] = $raw;
            $current['state'] = $refundId === null ? 'uncertain' : 'accepted';
            if ($refundId !== null) {
                $current['provider_refund_id'] = $refundId;
            }
            $this->saveClaim($payment, $current);
        });
    }

    private function validReference(mixed $reference): bool
    {
        return is_string($reference) && preg_match('/\A[A-Za-z0-9_-]{1,255}\z/', $reference) === 1;
    }

    private function samePayment(Payment $payment, array $claim): bool
    {
        return $payment->method === PaymentMethod::CHAPA
            && $payment->transaction_reference === ($claim['payment_reference'] ?? null)
            && $payment->amount === ($claim['amount'] ?? null)
            && $payment->currency === ($claim['currency'] ?? null)
            && in_array($payment->status, [PaymentTransactionStatus::PAID, PaymentTransactionStatus::COMPLETED], true);
    }

    private function matchesOptionalInitiationFields(array $data, array $claim): bool
    {
        return (! array_key_exists('payment_reference', $data) || $data['payment_reference'] === $claim['provider_payment_reference'])
            && (! array_key_exists('amount', $data) || ChapaSettlementRules::minorUnits($data['amount']) === ChapaSettlementRules::minorUnits($claim['amount']))
            && (! array_key_exists('currency', $data) || $data['currency'] === $claim['currency'])
            && (! isset($data['merchant_reference']) || $data['merchant_reference'] === $claim['merchant_reference']);
    }

    private function verifiedRefundMatches(array $raw, array $claim): bool
    {
        $data = $raw['data'] ?? null;

        return ($raw['status'] ?? null) === 'success'
            && is_array($data)
            && ($data['ref_id'] ?? null) === $claim['provider_refund_id']
            && ($data['payment_reference'] ?? null) === $claim['provider_payment_reference']
            && ($data['merchant_reference'] ?? null) === $claim['merchant_reference']
            && ChapaSettlementRules::minorUnits($data['amount'] ?? null) === ChapaSettlementRules::minorUnits($claim['amount'])
            && ($data['currency'] ?? null) === $claim['currency']
            && in_array($data['status'] ?? null, ['initiated', 'processing', 'refunded', 'reversed'], true);
    }
}
