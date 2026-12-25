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
        'transaction_reference' => 'duplicate-refund']);
    $input = ['kind' => 'refund', 'barrier' => 'refund', 'payment' => $payment->id];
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
