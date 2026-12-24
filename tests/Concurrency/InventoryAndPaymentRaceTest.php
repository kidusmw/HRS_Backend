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

    return $results;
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
});

it('B09 T05 prevent online fulfillment and a walk-in selling the same room', function () {
    [$online, $payment] = hrsRaceOnline($this, 'mixed-race', 'overlap');
    $results = hrsRunRace($this, $online, hrsRaceWalkin($this, 'b'));
    $this->assertSame(1, Reservation::where('room_id', $this->room->id)->count(), json_encode($results));
    expect(hrsRaceProviderCalls($this, 'verify'))->toBe(1);
    expect(Payment::whereNotNull('reservation_id')->count())->toBe(1);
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
    $this->assertSame(2, collect($results)->where('status', 200)->count(), json_encode($results));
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
});
