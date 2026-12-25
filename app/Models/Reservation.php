<?php

namespace App\Models;

use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionStatus;
use App\Support\MinorUnits;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class Reservation extends Model
{
    use HasFactory;

    // V1 room rates and reservation quotes are denominated in ETB.
    public const CURRENCY = 'ETB';

    protected $fillable = [
        'room_id',
        'user_id',
        'guest_name',
        'guest_email',
        'guest_phone',
        'check_in',
        'check_out',
        'status',
        'is_walk_in',
        'total_amount',
        'payment_status',
        'guests',
        'special_requests',
    ];

    protected function casts(): array
    {
        return [
            'check_in' => 'date',
            'check_out' => 'date',
            'is_walk_in' => 'boolean',
            'guests' => 'integer',
            'total_amount' => 'decimal:2',
            'payment_status' => PaymentStatus::class,
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /**
     * Get the attributes that should be included in the model's array/JSON representation.
     */
    protected function visible(): array
    {
        return [
            'id',
            'room_id',
            'user_id',
            'guest_name',
            'guest_email',
            'guest_phone',
            'check_in',
            'check_out',
            'status',
            'is_walk_in',
            'total_amount',
            'payment_status',
            'guests',
            'special_requests',
            'created_at',
            'updated_at',
        ];
    }

    /**
     * Get the room for this reservation
     */
    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    /**
     * Get the user who made this reservation
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * Sum recorded captures in the reservation currency only.
     * Read endpoints may pass their already eager-loaded payment collection.
     */
    public function capturedMinorUnits(?iterable $payments = null): int
    {
        return $this->financialTotals($payments ?? $this->payments()->get())['captured'];
    }

    private function financialTotals(iterable $payments): array
    {
        $captured = 0;
        $refunded = 0;

        foreach ($payments as $payment) {
            if (strtoupper($payment->currency) !== self::CURRENCY) {
                continue;
            }

            $amount = MinorUnits::parse($payment->amount);
            if ($amount === null || $amount <= 0) {
                continue;
            }

            if (in_array($payment->status, [PaymentTransactionStatus::PAID, PaymentTransactionStatus::COMPLETED], true)) {
                $captured += $amount;
            } elseif ($payment->status === PaymentTransactionStatus::REFUNDED) {
                $refunded += $amount;
            }
        }

        return ['captured' => $captured, 'refunded' => $refunded];
    }

    /**
     * A confirmed refund may establish REFUNDED when all collected ETB
     * funds were returned. Recalculation preserves that established state.
     * Historical refunded rows alone do not create a new refund transition.
     *
     * Existing-reservation writers must lock the reservation before modifying
     * any payment contributing to this aggregate, then use the same transaction.
     */
    public function calculatePaymentStatus(bool $persist = true, bool $confirmedRefund = false): PaymentStatus
    {
        if (! $persist) {
            return $this->derivePaymentStatus($confirmedRefund);
        }

        return DB::transaction(function () use ($confirmedRefund) {
            $reservation = self::query()->lockForUpdate()->findOrFail($this->getKey());
            $status = $reservation->derivePaymentStatus($confirmedRefund);
            $reservation->payment_status = $status;
            $reservation->save();
            $this->payment_status = $status;

            return $status;
        });
    }

    private function derivePaymentStatus(bool $confirmedRefund): PaymentStatus
    {
        $total = MinorUnits::parse($this->total_amount);
        $totals = $this->financialTotals($this->payments()->get());

        if ($total !== null && $totals['captured'] > 0 && $totals['captured'] >= $total) {
            return PaymentStatus::PAID;
        }

        if ($totals['captured'] === 0 && $totals['refunded'] > 0
            && ($confirmedRefund || $this->payment_status === PaymentStatus::REFUNDED)) {
            return PaymentStatus::REFUNDED;
        }

        return PaymentStatus::PENDING;
    }
}
