<?php

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\Process\Process;

beforeEach(function () {
    if (getenv('HRS_CONCURRENCY_TESTS') !== '1') {
        $this->markTestSkipped('Explicit isolated MySQL concurrency opt-in required.');
    }
    expect(app()->environment('testing'))->toBeTrue()
        ->and(config('database.default'))->toBe('mysql')
        ->and(config('database.connections.mysql.host'))->toBe('127.0.0.1')
        ->and(config('database.connections.mysql.database'))->toBe('hrs_ci')
        ->and(config('database.connections.mysql.url'))->toBeNull();
    $this->assertSame(0, Artisan::call('migrate:fresh', ['--force' => true]));
    $this->raceDir = sys_get_temp_dir().'/hrs-auth-race-'.bin2hex(random_bytes(12));
    File::makeDirectory($this->raceDir, 0700);
    $this->target = User::factory()->create(['password' => 'original-password-123']);
    $this->admin = User::factory()->create(['role' => UserRole::SUPERADMIN]);
    $this->adminToken = $this->admin->createToken('admin')->plainTextToken;
    $this->oldToken = $this->target->createToken('legacy')->plainTextToken;
});

afterEach(function () {
    if (isset($this->raceDir)) {
        File::deleteDirectory($this->raceDir);
    }
});

function ir01WaitForMarker(string $path, Process $process): bool
{
    $until = microtime(true) + 15;
    do {
        clearstatcache(true, $path);
        if (is_file($path)) {
            return true;
        }
        if (! $process->isRunning()) {
            return false;
        }
        usleep(10000);
    } while (microtime(true) < $until);

    return false;
}

function ir01RunCredentialRace($test, array $a, array $b): array
{
    $workers = [];
    $results = [];
    try {
        foreach (['a' => $a, 'b' => $b] as $id => $payload) {
            $worker = new Process([PHP_BINARY, base_path('tests/Support/credential-race-worker.php')],
                base_path(), null, json_encode($payload + [
                    'worker' => $id, 'dir' => $test->raceDir, 'email' => $test->target->email,
                ], JSON_THROW_ON_ERROR), 45);
            $workers[$id] = $worker;
            $worker->start();
            if ($id === 'a') {
                $test->assertTrue(ir01WaitForMarker($test->raceDir.'/a.read', $worker), 'First worker never reached credential read.');
            }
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

    expect($results['a']['connection'])->not->toBe($results['b']['connection'])
        ->and($results['a']['paused'])->toBeTrue()
        ->and($results['a']['peer_started'])->toBeTrue();
    $test->assertFileExists($test->raceDir.'/b.started');
    $test->assertFileExists($test->raceDir.'/b.finished');

    return $results;
}

it('IR01 F03 permits exactly one concurrent consumption of the same recovery token', function () {
    $token = Password::createToken($this->target);
    $passwords = ['a' => 'new-password-worker-a', 'b' => 'new-password-worker-b'];
    $results = ir01RunCredentialRace($this, [
        'kind' => 'recover', 'token' => $token, 'password' => $passwords['a'], 'pause' => 'recovery-read',
    ], [
        'kind' => 'recover', 'token' => $token, 'password' => $passwords['b'],
    ]);
    $statuses = [$results['a']['status'], $results['b']['status']];
    sort($statuses);
    expect($statuses)->toBe([200, 400]);
    $winner = $results['a']['status'] === 200 ? 'a' : 'b';
    expect(Hash::check($passwords[$winner], $this->target->fresh()->password))->toBeTrue()
        ->and(Password::tokenExists($this->target->fresh(), $token))->toBeFalse()
        ->and($this->target->tokens()->count())->toBe(0)
        ->and(PersonalAccessToken::findToken($this->adminToken))->not->toBeNull();
});

it('IR01 F03 leaves no bearer token issued against a password invalidated by a racing administrative reset', function () {
    $results = ir01RunCredentialRace($this, [
        'kind' => 'login', 'password' => 'original-password-123', 'pause' => 'account-read',
    ], [
        'kind' => 'admin-reset', 'target_id' => $this->target->id, 'actor_token' => $this->adminToken,
    ]);
    expect($results['b']['status'])->toBe(200)
        ->and($results['a']['status'])->toBeIn([200, 401])
        ->and(Hash::check('original-password-123', $this->target->fresh()->password))->toBeFalse()
        ->and($this->target->tokens()->count())->toBe(0)
        ->and(PersonalAccessToken::findToken($this->oldToken))->toBeNull()
        ->and(PersonalAccessToken::findToken($this->adminToken))->not->toBeNull();
    if ($results['a']['status'] === 200) {
        expect($results['a']['issued_token_id'])->not->toBeNull();
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $results['a']['issued_token_id']]);
    }
});
