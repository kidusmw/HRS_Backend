<?php

namespace App\Actions\Payments\Chapa;

use App\DTO\Payments\Chapa\VerifyChapaPaymentResponseDto;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionStatus;
use App\Enums\RoomStatus;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\ReservationIntent;
use App\Models\Room;
use App\Services\Chapa\ChapaClient;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class HandleChapaWebhookAction
{
    public function __construct(
        private ChapaClient $chapaClient
    ) {}

    /**
     * Verify signature and capture before attempting local fulfillment.
     */
    public function execute(array $webhookData, array $signatures = [], ?string $rawBody = null): void
    {
        if (! $this->verifySignature($signatures, $rawBody)) {
            Log::warning('Chapa webhook: invalid signature', [
                'has_signatures' => ! empty($signatures),
            ]);

            throw new HttpResponseException(
                response()->json([
                    'message' => 'Invalid webhook signature',
                ], 401)
            );
        }

        $txRef = $webhookData['tx_ref'] ?? null;
        if (! is_string($txRef) || $txRef === '') {
            Log::warning('Chapa webhook missing or invalid tx_ref');

            return;
        }

        // Fast replay path only; never use this model for writes after network I/O.
        $payment = Payment::where('transaction_reference', $txRef)->first();
        if (! $payment || $payment->method !== PaymentMethod::CHAPA) {
            Log::warning('Chapa webhook: payment not found or wrong method', ['tx_ref' => $txRef]);

            return;
        }

        if (ChapaSettlementRules::settled($payment)) {
            if (ChapaSettlementRules::awaitsFulfillment($payment)) {
                $this->fulfill($txRef);
            }

            return;
        }

        $verification = $this->chapaClient->verifyPayment($txRef);

        // Commit the provider observation before attempting any reservation write.
        $shouldFulfill = DB::transaction(function () use ($txRef, $verification, $webhookData): bool {
            $payment = $this->lockedPayment($txRef);
            if (! $payment) {
                return false;
            }

            if (ChapaSettlementRules::settled($payment)) {
                return ChapaSettlementRules::awaitsFulfillment($payment);
            }

            $intent = $payment->reservationIntent()->lockForUpdate()->first();
            if (! $intent || ! ChapaSettlementRules::matches($payment, $intent, $verification)) {
                Log::warning('Chapa webhook: verification does not match recorded payment and intent', [
                    'payment_id' => $payment->id,
                ]);

                return false;
            }

            $newPaymentStatus = ChapaSettlementRules::status($verification, PaymentTransactionStatus::PAID);

            if ($newPaymentStatus === PaymentTransactionStatus::PAID) {
                ChapaSettlementRules::recordCapture($payment, $intent, $verification, $newPaymentStatus, [
                    'webhook_data' => $webhookData,
                ]);

                return ChapaSettlementRules::awaitsFulfillment($payment);
            }

            $payment->status = $newPaymentStatus;
            if ($newPaymentStatus === PaymentTransactionStatus::FAILED && $intent->status === 'pending') {
                $intent->status = 'failed';
                $intent->save();
            }
            $payment->meta = array_merge($payment->meta ?? [], [
                'chapa_verification' => $verification->raw,
                'webhook_data' => $webhookData,
            ]);
            $payment->save();

            return false;
        });

        if ($shouldFulfill) {
            $this->fulfill($txRef);
        }
    }

    private function lockedPayment(string $txRef): ?Payment
    {
        $payments = Payment::where('transaction_reference', $txRef)
            ->orderBy('id')
            ->lockForUpdate()
            ->limit(2)
            ->get();

        if ($payments->count() !== 1 || $payments->first()->method !== PaymentMethod::CHAPA) {
            Log::warning('Chapa webhook: missing, ambiguous or wrong-method payment', ['tx_ref' => $txRef]);

            return null;
        }

        return $payments->first();
    }

    private function fulfill(string $txRef): void
    {
        DB::transaction(function () use ($txRef) {
            $payment = $this->lockedPayment($txRef);
            if (! $payment || ! ChapaSettlementRules::awaitsFulfillment($payment)) {
                return;
            }

            $intent = $payment->reservationIntent()->lockForUpdate()->first();
            $raw = $payment->meta['chapa_verification'] ?? null;
            $status = is_array($raw) ? ($raw['data']['status'] ?? null) : null;
            if (! $intent || ! is_string($status)
                || ! ChapaSettlementRules::matches($payment, $intent, new VerifyChapaPaymentResponseDto($txRef, $status, $raw))
                || ChapaSettlementRules::status(new VerifyChapaPaymentResponseDto($txRef, $status, $raw), PaymentTransactionStatus::PAID) !== PaymentTransactionStatus::PAID) {
                ChapaSettlementRules::requireReconciliation($payment, 'capture_evidence_mismatch');

                return;
            }

            if (ChapaSettlementRules::intentDeadlinePassed($intent)) {
                ChapaSettlementRules::requireReconciliation($payment, 'intent_deadline_unavailable_or_passed');

                return;
            }

            if ($intent->status === 'confirmed' || $intent->status === 'expired'
                || $intent->payments()->whereNotNull('reservation_id')->exists()) {
                ChapaSettlementRules::requireReconciliation($payment, 'intent_not_fulfillable');

                return;
            }

            // Preserve the existing allocation policy; CP04 owns inventory changes.
            $room = $this->assignRoom($intent);
            if (! $room) {
                throw new HttpResponseException(response()->json([
                    'message' => 'Payment captured; reservation fulfillment is pending.',
                ], 503));
            }

            // Room locking may have waited beyond the deadline. Recheck at
            // the last decision point before creating the reservation.
            if (ChapaSettlementRules::intentDeadlinePassed($intent)) {
                ChapaSettlementRules::requireReconciliation($payment, 'intent_deadline_unavailable_or_passed');

                return;
            }

            $reservation = Reservation::create([
                'room_id' => $room->id,
                'user_id' => $intent->user_id,
                'guest_name' => $intent->user->name,
                'guest_email' => $intent->user->email,
                'guest_phone' => $intent->user->phone_number,
                'check_in' => $intent->check_in,
                'check_out' => $intent->check_out,
                'status' => 'confirmed',
                'total_amount' => $intent->total_amount,
                'payment_status' => PaymentStatus::PAID,
                'guests' => 1,
            ]);

            $payment->reservation_id = $reservation->id;
            $payment->meta = array_merge($payment->meta ?? [], ['fulfillment_state' => 'fulfilled']);
            $payment->save();

            $intent->status = 'confirmed';
            $intent->save();

            Log::info('Chapa webhook: reservation confirmed', [
                'tx_ref' => $payment->transaction_reference,
                'reservation_id' => $reservation->id,
                'room_id' => $room->id,
            ]);
        });
    }

    /**
     * Assign an available room for the intent (with locking to prevent double booking)
     */
    private function assignRoom(ReservationIntent $intent): ?Room
    {
        return DB::transaction(function () use ($intent) {
            // Lock and select available room
            $room = Room::where('hotel_id', $intent->hotel_id)
                ->where('type', $intent->room_type)
                ->where('status', RoomStatus::AVAILABLE)
                ->lockForUpdate()
                ->first();

            if (! $room) {
                return null;
            }

            // Double-check no overlapping reservations
            $hasOverlap = Reservation::where('room_id', $room->id)
                ->whereIn('status', ['pending', 'confirmed', 'checked_in'])
                ->where(function ($q) use ($intent) {
                    $q->where(function ($sub) use ($intent) {
                        $sub->whereBetween('check_in', [$intent->check_in->toDateString(), $intent->check_out->toDateString()]);
                    })
                        ->orWhere(function ($sub) use ($intent) {
                            $sub->whereBetween('check_out', [$intent->check_in->toDateString(), $intent->check_out->toDateString()]);
                        })
                        ->orWhere(function ($sub) use ($intent) {
                            $sub->where('check_in', '<=', $intent->check_in->toDateString())
                                ->where('check_out', '>=', $intent->check_out->toDateString());
                        });
                })
                ->exists();

            if ($hasOverlap) {
                return null;
            }

            return $room;
        });
    }

    private function verifySignature(array $signatures, ?string $rawBody): bool
    {
        $secret = config('services.chapa.webhook_secret');
        if (empty($secret)) {
            Log::error('Chapa webhook secret is not configured (CHAPA_WEBHOOK_SECRET)');

            return false;
        }

        if (empty($signatures) || $rawBody === null) {
            return false;
        }

        $expectedRaw = hash_hmac('sha256', $rawBody, $secret);
        $expectedTrimmed = hash_hmac('sha256', trim($rawBody), $secret);

        foreach ($signatures as $sig) {
            $sig = trim((string) $sig);

            // Handle possible prefix format: sha256=<hex>
            if (str_starts_with($sig, 'sha256=')) {
                $sig = substr($sig, 7);
            }

            if (hash_equals($expectedRaw, $sig) || hash_equals($expectedTrimmed, $sig)) {
                return true;
            }
        }

        return false;
    }
}
