<?php

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionStatus;
use App\Enums\RoomStatus;
use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\ReservationIntent;
use App\Models\Room;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

beforeEach(function () {
    if (getenv('HRS_CONCURRENCY_TESTS') !== '1') {
        $this->markTestSkipped('Explicit isolated MySQL concurrency opt-in required.');
    }
    // Fail closed BEFORE fresh migrations. Do not use RefreshDatabase here.
    expect(app()->environment('testing'))->toBeTrue()
        ->and(config('database.default'))->toBe('mysql')
        ->and(config('database.connections.mysql.host'))->toBe('127.0.0.1')
        ->and(config('database.connections.mysql.database'))->toBe('hrs_ci')
        ->and(config('database.connections.mysql.url'))->toBeNull();
    $this->assertSame(0, Artisan::call('migrate:fresh', ['--force' => true]));
    $this->raceDir = sys_get_temp_dir().'/hrs-race-'.bin2hex(random_bytes(12));
    File::makeDirectory($this->raceDir, 0700);
    $this->hotel = Hotel::factory()->create();
    $this->room = Room::factory()->create(['hotel_id' => $this->hotel->id, 'type' => 'Standard', 'price' => 100, 'status' => RoomStatus::AVAILABLE]);
    $this->start = now()->addDay()->toDateString();
    $this->end = now()->addDays(3)->toDateString();
});

afterEach(function () {
    if (isset($this->raceDir)) {
        File::deleteDirectory($this->raceDir);
    }
});

function hrsRaceWalkin($test, string $worker): array
{
    $actor = User::factory()->create(['hotel_id' => $test->hotel->id, 'role' => UserRole::RECEPTIONIST]);
    return ['kind' => 'walkin', 'barrier' => 'overlap', 'token' => $actor->createToken('test')->plainTextToken,
        'payload' => ['guestName' => "Guest $worker", 'guestEmail' => "race-$worker@example.test",
            'roomNumber' => $test->room->id, 'checkIn' => $test->start, 'checkOut' => $test->end, 'paymentMethod' => 'cash']];
}

function hrsRaceOnline($test, string $ref, string $barrier): array
{
    $user = User::factory()->create();
    $intent = ReservationIntent::create(['user_id' => $user->id, 'hotel_id' => $test->hotel->id, 'room_type' => 'Standard',
        'check_in' => $test->start, 'check_out' => $test->end, 'nights' => 2, 'total_amount' => 200,
        'currency' => 'ETB', 'status' => 'pending', 'expires_at' => now()->addHour()]);
    $payment = Payment::create(['reservation_intent_id' => $intent->id, 'amount' => 200, 'currency' => 'ETB',
        'method' => PaymentMethod::CHAPA, 'status' => PaymentTransactionStatus::INITIATED, 'transaction_reference' => $ref]);
    return [['kind' => 'webhook', 'barrier' => $barrier, 'ref' => $ref], $payment];
}

function hrsRunRace($test, array $a, array $b): array
{
    $workers = [];
    $results = [];
    try {
        foreach (['a' => $a, 'b' => $b] as $id => $payload) {
            $worker = new Process([PHP_BINARY, base_path('tests/Support/concurrency-worker.php')], base_path(), null,
                json_encode($payload + ['worker' => $id, 'dir' => $test->raceDir], JSON_THROW_ON_ERROR), 30);
            $worker->start();
            $workers[$id] = $worker;
        }
        foreach ($workers as $id => $worker) {
            $worker->wait();
            $test->assertSame(0, $worker->getExitCode(), $worker->getErrorOutput());
            $results[$id] = json_decode($worker->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        }
    } finally {
        foreach ($workers as $worker) {
            if ($worker->isRunning()) {
                $worker->stop(1);
            }
        }
    }
    expect($results['a']['connection'])->not->toBe($results['b']['connection']);
    $test->assertFileExists($test->raceDir.'/a.ready');
    $test->assertFileExists($test->raceDir.'/b.ready');

    foreach ($results as $id => $result) {
        $test->assertIsBool($result['race_point']['reached']);
        $test->assertSame(is_file($test->raceDir."/$id.race"), $result['race_point']['reached']);
        $test->assertTrue($result['race_point']['reached'] ? is_bool($result['race_point']['peer_reached_in_window']) : $result['race_point']['peer_reached_in_window'] === null);
    }
    // Retain structured race diagnostics even on a passing schedule.
    fwrite(STDERR, 'RACE DIAGNOSTICS '.json_encode($results, JSON_THROW_ON_ERROR).PHP_EOL);
    return $results;
}

function hrsAssertWalkinOutcome($test, array $result, bool $winner): void
{
    $test->assertArrayNotHasKey('error', $result, json_encode($result));
    if ($winner) {
        $test->assertSame(201, $result['status'], json_encode($result));
    } else {
        $test->assertContains($result['status'], [409, 422], json_encode($result));
        $test->assertContains($result['response_message'], [
            'Room is already booked for the selected dates', 'Room is not available',
        ], json_encode($result));
    }
}

function hrsRaceProviderCalls($test, string $operation): int
{
    $count = 0;
    foreach (['a', 'b'] as $id) {
        $path = $test->raceDir."/$id.$operation";
        if (is_file($path)) {
            $count += count(file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
        }
    }
    return $count;
}

it('B09 prevents overlapping walk-ins through independent committed MySQL sessions', function () {
    $results = hrsRunRace($this, hrsRaceWalkin($this, 'a'), hrsRaceWalkin($this, 'b'));
    $this->assertSame(1, Reservation::where('room_id', $this->room->id)->count(), json_encode($results));
    expect(Payment::count())->toBe(1);
    expect(collect($results)->where('status', 201)->count())->toBe(1);
    expect(Payment::sole()->reservation_id)->toBe(Reservation::sole()->id);
    foreach ($results as $result) {
        hrsAssertWalkinOutcome($this, $result, $result['status'] === 201);
    }
});

it('B09 T05 prevent online fulfillment and a walk-in selling the same room', function () {
    [$online, $payment] = hrsRaceOnline($this, 'mixed-race', 'overlap');
    $results = hrsRunRace($this, $online, hrsRaceWalkin($this, 'b'));
    $this->assertSame(1, Reservation::where('room_id', $this->room->id)->count(), json_encode($results));
    expect(hrsRaceProviderCalls($this, 'verify'))->toBe(1);
    expect(Payment::whereNotNull('reservation_id')->count())->toBe(1);
    $reservation = Reservation::sole();
    $walkinWon = $reservation->is_walk_in;
    hrsAssertWalkinOutcome($this, $results['b'], $walkinWon);
    $this->assertArrayNotHasKey('error', $results['a'], json_encode($results));
    $this->assertSame(200, $results['a']['status'], json_encode($results));
    expect($payment->fresh()->reservation_id)->toBe($walkinWon ? null : $reservation->id);
    if (! $walkinWon) {
        expect($payment->fresh()->status)->toBe(PaymentTransactionStatus::PAID);
    }
    // This asserts local inventory safety only; recovery for a paid but
    // unfulfilled external transaction is a separate B07 obligation.
});

it('T05 handles simultaneous duplicate successful webhooks without duplicate fulfillment', function () {
    [$online, $payment] = hrsRaceOnline($this, 'duplicate-webhook', 'verify');
    $results = hrsRunRace($this, $online, $online);
    $this->assertSame(1, Reservation::count(), json_encode($results));
    expect($payment->fresh()->reservation_id)->toBe(Reservation::sole()->id)
        ->and($payment->fresh()->status)->toBe(PaymentTransactionStatus::PAID)
        ->and(Payment::count())->toBe(1);
    foreach ($results as $result) {
        $this->assertArrayNotHasKey('error', $result, json_encode($result));
        $this->assertSame(200, $result['status'], json_encode($result));
    }
});

it('T03 never calls the external refund twice for the same payment', function () {
    $reservation = Reservation::factory()->create(['room_id' => $this->room->id, 'total_amount' => 200, 'payment_status' => PaymentStatus::PAID]);
    $payment = Payment::create(['reservation_id' => $reservation->id, 'amount' => 200, 'currency' => 'ETB',
        'method' => PaymentMethod::CHAPA, 'status' => PaymentTransactionStatus::PAID, 'paid_at' => now(),
        'transaction_reference' => 'duplicate-refund',
        'meta' => ['chapa_verification' => ['data' => ['tx_ref' => 'duplicate-refund', 'reference' => 'provider-duplicate-refund', 'status' => 'success', 'amount' => '200.00', 'currency' => 'ETB']]]]);
    $input = ['kind' => 'refund', 'barrier' => 'refund', 'payment' => $payment->id, 'actor' => $reservation->user_id];
    $results = hrsRunRace($this, $input, $input);
    $this->assertSame(1, hrsRaceProviderCalls($this, 'refund'), json_encode($results));
    expect($payment->fresh()->status)->toBe(PaymentTransactionStatus::REFUNDED)
        ->and($reservation->fresh()->payment_status)->toBe(PaymentStatus::REFUNDED);
    $this->assertGreaterThanOrEqual(1, collect($results)->where('status', 200)->count());
    foreach ($results as $result) {
        if (isset($result['error'])) {
            $this->assertSame(\App\Exceptions\Payments\PaymentNotCompletedException::class, $result['error'], json_encode($result));
            $this->assertSame('Payment must be completed before it can be refunded', $result['message']);
        } else {
            $this->assertSame(200, $result['status'], json_encode($result));
        }
    }
});


it('B07 recovers a committed capture across separate MySQL processes after inventory failure', function () {
    [$online, $payment] = hrsRaceOnline($this, 'physical-recovery', 'serial');
    $this->room->update(['status' => RoomStatus::MAINTENANCE]);
    $run = function (string $worker, bool $unavailable) use ($online) {
        $input = array_merge($online, [
            'kind' => 'webhook-http',
            'worker' => $worker,
            'dir' => $this->raceDir,
            'provider_unavailable' => $unavailable,
        ]);
        $process = new Process([PHP_BINARY, base_path('tests/Support/concurrency-worker.php')], base_path(), null,
            json_encode($input, JSON_THROW_ON_ERROR), 30);
        $process->mustRun();

        return json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    };

    $first = $run('a', false);
    $this->assertArrayNotHasKey('error', $first);
    expect($first['status'])->toBe(503)
        ->and($first['transaction_level'])->toBe(0)
        ->and($payment->fresh()->status)->toBe(PaymentTransactionStatus::PAID)
        ->and($payment->fresh()->reservation_id)->toBeNull()
        ->and($payment->fresh()->meta['fulfillment_state'])->toBe('pending')
        ->and($payment->fresh()->meta['chapa_verification']['data']['tx_ref'])->toBe('physical-recovery')
        ->and($payment->fresh()->paid_at)->not->toBeNull()
        ->and(Reservation::count())->toBe(0);
    $paidAt = $payment->fresh()->paid_at;
    $this->room->update(['status' => RoomStatus::AVAILABLE]);

    $second = $run('b', true);
    $this->assertArrayNotHasKey('error', $second);
    expect($second['connection'])->not->toBe($first['connection'])
        ->and($second['status'])->toBe(200)
        ->and($second['transaction_level'])->toBe(0)
        ->and(hrsRaceProviderCalls($this, 'verify'))->toBe(1)
        ->and($payment->fresh()->paid_at->eq($paidAt))->toBeTrue()
        ->and($payment->fresh()->reservation_id)->toBe(Reservation::sole()->id)
        ->and($payment->fresh()->meta['fulfillment_state'])->toBe('fulfilled')
        ->and($payment->fresh()->reservationIntent->status)->toBe('confirmed')
        ->and(Payment::count())->toBe(1);
    fwrite(STDERR, 'CAPTURE RECOVERY DIAGNOSTICS '.json_encode([$first, $second], JSON_THROW_ON_ERROR).PHP_EOL);
});

it('T05 serializes public verification and signed webhook delivery for the same capture', function () {
    [$online, $payment] = hrsRaceOnline($this, 'cross-path-capture', 'verify');
    $results = hrsRunRace($this, array_merge($online, ['kind' => 'verify-http']), array_merge($online, ['kind' => 'webhook-http']));
    foreach ($results as $result) {
        $this->assertArrayNotHasKey('error', $result, json_encode($result));
        $this->assertSame(200, $result['status'], json_encode($result));
        $this->assertSame(0, $result['transaction_level']);
        $this->assertTrue($result['race_point']['reached']);
        $this->assertTrue($result['race_point']['peer_reached_in_window']);
    }
    expect(hrsRaceProviderCalls($this, 'verify'))->toBe(2)
        ->and($payment->fresh()->status)->toBe(PaymentTransactionStatus::PAID)
        ->and($payment->fresh()->paid_at)->not->toBeNull()
        ->and($payment->fresh()->reservation_id)->toBe(Reservation::sole()->id)
        ->and($payment->fresh()->meta['fulfillment_state'])->toBe('fulfilled')
        ->and($payment->fresh()->reservationIntent->status)->toBe('confirmed')
        ->and(Payment::count())->toBe(1);
});


it('T04 retains a committed checkout claim when the process exits at provider I/O', function () {
    [$online, $fixturePayment] = hrsRaceOnline($this, 'checkout-crash-fixture', 'serial');
    $intentId = $fixturePayment->reservation_intent_id;
    // Only remove the synthetic setup payment, before any provider operation.
    $fixturePayment->delete();
    $run = function (string $id, bool $crash) use ($intentId) {
        return new Process([PHP_BINARY, base_path('tests/Support/concurrency-worker.php')], base_path(), null,
            json_encode([
                'kind' => 'initialize', 'barrier' => 'serial',
                'ref' => 'checkout-crash', 'intent' => $intentId,
                'worker' => $id, 'dir' => $this->raceDir, 'init_crash' => $crash,
            ], JSON_THROW_ON_ERROR), 30);
    };

    $first = $run('a', true);
    $first->run();
    $this->assertSame(73, $first->getExitCode(), $first->getErrorOutput());
    expect(file_get_contents($this->raceDir.'/a.init-level'))->toBe('0')
        ->and(hrsRaceProviderCalls($this, 'initialize'))->toBe(1);
    $payment = Payment::sole();
    expect($payment->transaction_reference)->toBe('checkout-crash')
        ->and($payment->reservation_intent_id)->toBe($intentId)
        ->and($payment->meta['init_state'])->toBe('in_flight')
        ->and($payment->status)->toBe(PaymentTransactionStatus::INITIATED)
        ->and($payment->paid_at)->toBeNull();

    $second = $run('b', false);
    $second->mustRun();
    $result = json_decode($second->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    expect($result['error'] ?? null)->toBe(\App\Exceptions\Payments\ChapaRequestFailedException::class)
        ->and($result['message'] ?? null)->toBe('Existing checkout requires reconciliation')
        ->and(hrsRaceProviderCalls($this, 'initialize'))->toBe(1)
        ->and(Payment::sole()->id)->toBe($payment->id)
        ->and(Reservation::count())->toBe(0);
});

it('T04 permits only one provider initialization for concurrent distinct references on one intent', function () {
    [$online, $fixturePayment] = hrsRaceOnline($this, 'checkout-race-fixture', 'serial');
    $intentId = $fixturePayment->reservation_intent_id;
    $fixturePayment->delete();
    $input = ['kind' => 'initialize', 'barrier' => 'initialize', 'intent' => $intentId];
    $results = hrsRunRace($this, $input + ['ref' => 'checkout-race-a'], $input + ['ref' => 'checkout-race-b']);

    expect(hrsRaceProviderCalls($this, 'initialize'))->toBe(1)
        ->and(collect($results)->where('status', 200)->count())->toBe(1)
        ->and(collect($results)->where('error', \App\Exceptions\Payments\ChapaRequestFailedException::class)->count())->toBe(1);
    $winner = collect($results)->firstWhere('status', 200);
    $loser = collect($results)->firstWhere('error', \App\Exceptions\Payments\ChapaRequestFailedException::class);
    expect($winner['transaction_level'])->toBe(0)
        ->and($loser['message'])->toBe('Existing checkout requires reconciliation');
    $payment = Payment::sole();
    expect($payment->transaction_reference)->toBe($winner['tx_ref'])
        ->and($payment->meta['init_state'])->toBe('ready')
        ->and($payment->meta['chapa_init_response']['checkout_url'])->toBe($winner['checkout_url'])
        ->and($payment->status)->toBe(PaymentTransactionStatus::INITIATED)
        ->and(Reservation::count())->toBe(0);
});


function hrsRefundFixture($test, bool $linked): Payment
{
    [$online, $payment] = hrsRaceOnline($test, 'refund-recovery', 'serial');
    $intent = $payment->reservationIntent;
    if ($linked) {
        $reservation = Reservation::factory()->create([
            'room_id' => $test->room->id, 'user_id' => $intent->user_id,
            'status' => 'confirmed', 'total_amount' => 200, 'payment_status' => PaymentStatus::PAID,
            'check_in' => $test->start, 'check_out' => $test->end,
        ]);
        $intent->update(['status' => 'confirmed']);
    }
    $payment->update([
        'reservation_id' => $reservation->id ?? null,
        'status' => PaymentTransactionStatus::PAID, 'paid_at' => now()->subMinute(),
        'meta' => ['original' => 'preserve', 'fulfillment_state' => $linked ? 'fulfilled' : 'pending',
            'chapa_verification' => ['status' => 'success', 'data' => [
                'tx_ref' => 'refund-recovery', 'reference' => 'provider-duplicate-refund',
                'status' => 'success', 'amount' => '200.00', 'currency' => 'ETB',
            ]]],
    ]);

    return $payment->fresh();
}

function hrsRefundProcess($test, Payment $payment, string $id, ?string $crash): Process
{
    return new Process([PHP_BINARY, base_path('tests/Support/concurrency-worker.php')], base_path(), null,
        json_encode([
            'kind' => 'refund', 'barrier' => 'serial', 'payment' => $payment->id,
            'actor' => $payment->reservationIntent->user_id, 'worker' => $id, 'dir' => $test->raceDir,
            'refund_crash' => $crash,
        ], JSON_THROW_ON_ERROR), 30);
}

it('T03 preserves a committed refund claim after process termination at the POST boundary', function () {
    $payment = hrsRefundFixture($this, true);
    $paidAt = $payment->paid_at;
    $first = hrsRefundProcess($this, $payment, 'a', 'post');
    $first->run();
    $this->assertSame(74, $first->getExitCode(), $first->getErrorOutput());
    expect(file_get_contents($this->raceDir.'/a.refund-level'))->toBe('0')
        ->and(hrsRaceProviderCalls($this, 'refund'))->toBe(1)
        ->and(hrsRaceProviderCalls($this, 'refund-verify'))->toBe(0);
    $claim = $payment->fresh()->meta['refund_claim'];
    expect($claim['state'])->toBe('in_flight')
        ->and($claim)->not->toHaveKey('provider_refund_id')
        ->and($claim['merchant_reference'])->toBeString()->not->toBeEmpty()
        ->and($payment->fresh()->status)->toBe(PaymentTransactionStatus::PAID)
        ->and($payment->fresh()->reservation->payment_status)->toBe(PaymentStatus::PAID);

    $second = hrsRefundProcess($this, $payment, 'b', null);
    $second->mustRun();
    $result = json_decode($second->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    expect($result['error'] ?? null)->toBe(\App\Exceptions\Payments\PaymentNotCompletedException::class)
        ->and(hrsRaceProviderCalls($this, 'refund'))->toBe(1)
        ->and(hrsRaceProviderCalls($this, 'refund-verify'))->toBe(0)
        ->and($payment->fresh()->meta['refund_claim'])->toBe($claim)
        ->and($payment->fresh()->paid_at->eq($paidAt))->toBeTrue()
        ->and($payment->fresh()->status)->toBe(PaymentTransactionStatus::PAID);
});

it('T03 resumes a committed accepted refund after process termination before verification response', function () {
    $payment = hrsRefundFixture($this, true);
    $paidAt = $payment->paid_at;
    $first = hrsRefundProcess($this, $payment, 'a', 'verify');
    $first->run();
    $this->assertSame(75, $first->getExitCode(), $first->getErrorOutput());
    expect(file_get_contents($this->raceDir.'/a.refund-level'))->toBe('0')
        ->and(file_get_contents($this->raceDir.'/a.refund-verify-level'))->toBe('0')
        ->and(hrsRaceProviderCalls($this, 'refund'))->toBe(1)
        ->and(hrsRaceProviderCalls($this, 'refund-verify'))->toBe(1)
        ->and($payment->fresh()->status)->toBe(PaymentTransactionStatus::PAID)
        ->and($payment->fresh()->reservation->payment_status)->toBe(PaymentStatus::PAID);
    $claim = $payment->fresh()->meta['refund_claim'];
    expect($claim['state'])->toBe('accepted')
        ->and($claim['provider_refund_id'])->toBe('duplicate-refund-id');

    $second = hrsRefundProcess($this, $payment, 'b', null);
    $second->mustRun();
    $result = json_decode($second->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    $this->assertArrayNotHasKey('error', $result);
    expect($result['status'])->toBe(200)
        ->and($result['transaction_level'])->toBe(0)
        ->and(hrsRaceProviderCalls($this, 'refund'))->toBe(1)
        ->and(hrsRaceProviderCalls($this, 'refund-verify'))->toBe(2)
        ->and($payment->fresh()->status)->toBe(PaymentTransactionStatus::REFUNDED)
        ->and($payment->fresh()->reservation->payment_status)->toBe(PaymentStatus::REFUNDED)
        ->and($payment->fresh()->meta['refund_claim']['merchant_reference'])->toBe($claim['merchant_reference'])
        ->and($payment->fresh()->meta['refund_claim']['state'])->toBe('refunded')
        ->and($payment->fresh()->paid_at->eq($paidAt))->toBeTrue()
        ->and($payment->fresh()->meta['original'])->toBe('preserve');
});

it('T03 T05 prevents webhook fulfillment during a committed refund claim on an unlinked capture', function () {
    $payment = hrsRefundFixture($this, false);
    $results = hrsRunRace($this,
        ['kind' => 'refund', 'barrier' => 'refund-first', 'payment' => $payment->id,
            'actor' => $payment->reservationIntent->user_id, 'wait_for_webhook' => true],
        ['kind' => 'webhook-http', 'barrier' => 'refund-first', 'ref' => $payment->transaction_reference,
            'wait_for_refund' => true]);
    foreach ($results as $result) {
        $this->assertArrayNotHasKey('error', $result, json_encode($result));
        expect($result['status'])->toBe(200)->and($result['transaction_level'])->toBe(0);
    }
    $this->assertFileExists($this->raceDir.'/b.webhook-done');
    expect(file_get_contents($this->raceDir.'/a.refund-level'))->toBe('0')
        ->and(hrsRaceProviderCalls($this, 'refund'))->toBe(1)
        ->and(hrsRaceProviderCalls($this, 'refund-verify'))->toBe(1)
        ->and(hrsRaceProviderCalls($this, 'verify'))->toBe(0)
        ->and(Reservation::count())->toBe(0)
        ->and(Payment::count())->toBe(1)
        ->and($payment->fresh()->reservation_id)->toBeNull()
        ->and($payment->fresh()->status)->toBe(PaymentTransactionStatus::REFUNDED)
        ->and($payment->fresh()->meta['fulfillment_state'])->toBe('refunded')
        ->and($payment->fresh()->reservationIntent->status)->toBe('failed');
});


it('T03 T05 refunds the actual linked capture when fulfillment commits first', function () {
    $payment = hrsRefundFixture($this, false);
    $results = hrsRunRace($this,
        ['kind' => 'webhook-http', 'barrier' => 'fulfillment-first', 'ref' => $payment->transaction_reference,
            'signal_fulfillment' => true],
        ['kind' => 'refund', 'barrier' => 'fulfillment-first', 'payment' => $payment->id,
            'actor' => $payment->reservationIntent->user_id, 'wait_for_fulfillment' => true]);
    foreach ($results as $result) {
        $this->assertArrayNotHasKey('error', $result, json_encode($result));
        expect($result['status'])->toBe(200)->and($result['transaction_level'])->toBe(0);
    }
    $this->assertFileExists($this->raceDir.'/a.webhook-done');
    $reservation = Reservation::sole();
    expect(hrsRaceProviderCalls($this, 'refund'))->toBe(1)
        ->and(hrsRaceProviderCalls($this, 'refund-verify'))->toBe(1)
        ->and(hrsRaceProviderCalls($this, 'verify'))->toBe(0)
        ->and(Payment::count())->toBe(1)
        ->and($payment->fresh()->reservation_id)->toBe($reservation->id)
        ->and($payment->fresh()->meta['refund_claim']['reservation_id'])->toBe($reservation->id)
        ->and($payment->fresh()->status)->toBe(PaymentTransactionStatus::REFUNDED)
        ->and($reservation->payment_status)->toBe(PaymentStatus::REFUNDED);
});


it('T21 serializes two distinct payment verifications for the same reservation aggregate', function () {
    $reservation = Reservation::factory()->create(['room_id' => $this->room->id, 'total_amount' => '100.00', 'payment_status' => PaymentStatus::PENDING]);
    foreach (['aggregate-race-a' => '33.33', 'aggregate-race-b' => '66.67'] as $ref => $amount) {
        Payment::create(['reservation_id' => $reservation->id, 'amount' => $amount, 'currency' => 'ETB',
            'method' => PaymentMethod::CHAPA, 'status' => PaymentTransactionStatus::INITIATED, 'transaction_reference' => $ref]);
    }
    $results = hrsRunRace($this,
        ['kind' => 'verify-http', 'barrier' => 'verify', 'ref' => 'aggregate-race-a', 'verify_amount' => '33.33'],
        ['kind' => 'verify-http', 'barrier' => 'verify', 'ref' => 'aggregate-race-b', 'verify_amount' => '66.67']);
    foreach ($results as $result) {
        $this->assertArrayNotHasKey('error', $result, json_encode($result));
        expect($result['status'])->toBe(200)
            ->and($result['transaction_level'])->toBe(0)
            ->and($result['race_point']['reached'])->toBeTrue()
            ->and($result['race_point']['peer_reached_in_window'])->toBeTrue();
    }
    expect(hrsRaceProviderCalls($this, 'verify'))->toBe(2)
        ->and(Payment::count())->toBe(2)
        ->and(Payment::where('status', 'completed')->count())->toBe(2)
        ->and($reservation->fresh()->capturedMinorUnits())->toBe(10000)
        ->and($reservation->fresh()->payment_status)->toBe(PaymentStatus::PAID);
});


it('B09 T05 conserves two distinct online captures when they compete for one room', function () {
    [$a, $paymentA] = hrsRaceOnline($this, 'online-competition-a', 'verify');
    [$b, $paymentB] = hrsRaceOnline($this, 'online-competition-b', 'verify');
    $a['kind'] = 'webhook-http';
    $b['kind'] = 'webhook-http';
    $results = hrsRunRace($this, $a, $b);

    foreach ($results as $result) {
        $this->assertArrayNotHasKey('error', $result, json_encode($result));
        expect($result['transaction_level'])->toBe(0)
            ->and($result['race_point']['reached'])->toBeTrue()
            ->and($result['race_point']['peer_reached_in_window'])->toBeTrue();
    }

    expect(hrsRaceProviderCalls($this, 'verify'))->toBe(2)
        ->and(Payment::count())->toBe(2)
        ->and(Payment::where('status', 'paid')->count())->toBe(2)
        ->and(Reservation::count())->toBe(1);

    $statuses = array_column($results, 'status');
    sort($statuses);
    expect($statuses)->toBe([200, 503]);

    $winner = Payment::whereNotNull('reservation_id')->sole();
    $loser = Payment::whereNull('reservation_id')->sole();
    expect($winner->reservation->room_id)->toBe($this->room->id)
        ->and($winner->reservation->payment_status)->toBe(PaymentStatus::PAID)
        ->and($winner->reservationIntent->status)->toBe('confirmed')
        ->and($winner->meta['fulfillment_state'])->toBe('fulfilled')
        ->and($loser->reservationIntent->status)->toBe('pending')
        ->and($loser->meta['fulfillment_state'])->toBe('pending')
        ->and($loser->paid_at)->not->toBeNull()
        ->and($winner->paid_at)->not->toBeNull()
        ->and($winner->amount)->toBe('200.00')
        ->and($loser->amount)->toBe('200.00');
    expect([$winner->id, $loser->id])->toContain($paymentA->id, $paymentB->id);
});
