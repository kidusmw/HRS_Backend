<?php

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionStatus;
use App\Models\Hotel;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\ReservationIntent;
use App\Models\User;
use App\Support\MinorUnits;
use Illuminate\Support\Facades\DB;

it('DB02-D preserves exact decimal capture totals, enum casts and structured metadata', function () {
    $reservation = Reservation::factory()->create(['total_amount' => '124.00', 'payment_status' => PaymentStatus::PENDING]);
    $meta = ['reference' => '000123', 'verified' => false, 'count' => 0, 'optional' => null, 'nested' => ['value' => '0.01']];
    foreach (['123.45', '0.55'] as $index => $amount) {
        Payment::create([
            'reservation_id' => $reservation->id,
            'amount' => $amount,
            'currency' => 'ETB',
            'method' => PaymentMethod::CASH,
            'status' => PaymentTransactionStatus::PAID,
            'transaction_reference' => 'db02-d-capture-'.$index,
            'paid_at' => '2026-12-28 00:15:00',
            'meta' => $meta,
        ]);
    }

    $payment = $reservation->payments()->where('transaction_reference', 'db02-d-capture-0')->sole();
    expect($payment->amount)->toBe('123.45')
        ->and($payment->method)->toBe(PaymentMethod::CASH)
        ->and($payment->status)->toBe(PaymentTransactionStatus::PAID)
        ->and($payment->meta)->toBe($meta)
        ->and($payment->paid_at->format('Y-m-d H:i:s'))->toBe('2026-12-28 00:15:00')
        ->and(MinorUnits::parse($payment->amount))->toBe(12345)
        ->and($reservation->capturedMinorUnits())->toBe(12400)
        ->and($reservation->calculatePaymentStatus())->toBe(PaymentStatus::PAID)
        ->and($reservation->fresh()->payment_status)->toBe(PaymentStatus::PAID);
});

it('DB02-D preserves calendar dates across month and year boundaries', function () {
    $intent = ReservationIntent::create([
        'user_id' => User::factory()->create()->id,
        'hotel_id' => Hotel::factory()->create()->id,
        'room_type' => 'Standard',
        'check_in' => '2026-12-31',
        'check_out' => '2027-01-02',
        'nights' => 2,
        'total_amount' => '99999999.99',
        'currency' => 'ETB',
        'status' => 'pending',
        'expires_at' => '2026-12-28 00:15:00',
    ])->fresh();

    expect($intent->check_in->toDateString())->toBe('2026-12-31')
        ->and($intent->check_out->toDateString())->toBe('2027-01-02')
        ->and($intent->nights)->toBe(2)
        ->and($intent->total_amount)->toBe('99999999.99')
        ->and(MinorUnits::parse($intent->total_amount))->toBe(9999999999)
        ->and($intent->expires_at->format('Y-m-d H:i:s'))->toBe('2026-12-28 00:15:00');
    expect(ReservationIntent::whereKey($intent->id)->whereDate('check_in', '2026-12-31')->exists())->toBeTrue()
        ->and(ReservationIntent::whereKey($intent->id)->whereDate('check_in', '2027-01-01')->exists())->toBeFalse();
});

it('DB02-D binds search data as values rather than SQL expressions', function () {
    $hotel = Hotel::factory()->create(['name' => "DB02 O'Reilly"]);
    $payload = "' OR 1=1 --";
    expect(Hotel::where('name', "DB02 O'Reilly")->sole()->id)->toBe($hotel->id)
        ->and(Hotel::where('name', $payload)->exists())->toBeFalse()
        ->and(DB::table('hotels')->where('id', $hotel->id)->value('name'))->toBe("DB02 O'Reilly");
});
