<?php

use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

function cp08BootstrapTarget(): string
{
    $connection = DB::connection();

    return sprintf('%s | %s | %s', $connection->getDriverName(), $connection->getConfig('host') ?: 'local', $connection->getDatabaseName());
}

function cp08BootstrapInputs($test, string $email = 'initial-admin@stayfinder.example.test', string $phone = '+251900001001', string $password = 'Fixture-only-Long-Phrase-42!', ?string $confirmation = null, bool $attested = true)
{
    return $test->artisan('stayfinder:bootstrap')
        ->expectsConfirmation('Initialize the database '.cp08BootstrapTarget().'?', 'yes')
        ->expectsQuestion('Administrator name', 'Initial Administrator')
        ->expectsQuestion('Administrator email', $email)
        ->expectsQuestion('Administrator phone (E.164)', $phone)
        ->expectsQuestion('Administrator password', $password)
        ->expectsQuestion('Confirm administrator password', $confirmation ?? $password)
        ->expectsConfirmation('Have you independently verified control of this email address?', $attested ? 'yes' : 'no');
}

it('CP08 bootstrap creates one verified initial superadministrator without demonstration records', function () {
    cp08BootstrapInputs($this)
        ->expectsOutput('Initial superadministrator created.')
        ->assertExitCode(0)->run();

    $user = User::sole();
    expect($user->name)->toBe('Initial Administrator')
        ->and($user->email)->toBe('initial-admin@stayfinder.example.test')
        ->and($user->phone_number)->toBe('+251900001001')
        ->and($user->role)->toBe(UserRole::SUPERADMIN)
        ->and($user->hotel_id)->toBeNull()
        ->and($user->active)->toBeTrue()
        ->and($user->email_verified_at)->not->toBeNull()
        ->and(Hash::check('Fixture-only-Long-Phrase-42!', $user->password))->toBeTrue()
        ->and($user->tokens()->count())->toBe(0)
        ->and(Hotel::count())->toBe(0);
});

it('CP08 bootstrap declines database confirmation before writing', function () {
    $this->artisan('stayfinder:bootstrap')
        ->expectsConfirmation('Initialize the database '.cp08BootstrapTarget().'?', 'no')
        ->assertExitCode(1)->run();

    expect(User::count())->toBe(0);
});

it('CP08 bootstrap rejects noninteractive invocation', function () {
    expect(Artisan::call('stayfinder:bootstrap', ['--no-interaction' => true]))->toBe(1)
        ->and(User::count())->toBe(0);
});

it('CP08 bootstrap rejects weak or mismatched passwords without writes', function (string $password, string $confirmation) {
    $this->artisan('stayfinder:bootstrap')
        ->expectsConfirmation('Initialize the database '.cp08BootstrapTarget().'?', 'yes')
        ->expectsQuestion('Administrator name', 'Initial Administrator')
        ->expectsQuestion('Administrator email', 'initial-admin@stayfinder.example.test')
        ->expectsQuestion('Administrator phone (E.164)', '+251900001001')
        ->expectsQuestion('Administrator password', $password)
        ->expectsQuestion('Confirm administrator password', $confirmation)
        ->assertExitCode(1)->run();

    expect(User::count())->toBe(0);
})->with([
    ['password', 'password'],
    ['Fixture-only-Long-Phrase-42!', 'Fixture-only-Long-Phrase-43!'],
    [str_repeat('a', 73), str_repeat('a', 73)],
]);

it('CP08 bootstrap requires explicit email ownership attestation', function () {
    cp08BootstrapInputs($this, attested: false)->assertExitCode(1)->run();

    expect(User::count())->toBe(0);
});

it('CP08 bootstrap repeats without changing existing credentials or timestamps', function () {
    cp08BootstrapInputs($this)->assertExitCode(0)->run();
    $before = User::sole()->getRawOriginal();
    $this->travel(1)->days();

    cp08BootstrapInputs($this, password: 'Different-fixture-Long-Phrase-99!')
        ->expectsOutput('Initial superadministrator already exists; no changes made.')
        ->assertExitCode(0)->run();

    expect(User::count())->toBe(1)
        ->and(User::sole()->getRawOriginal())->toBe($before);
});

it('CP08 bootstrap never promotes an existing client or reuses a conflicting phone', function (string $email, string $phone) {
    $existing = User::factory()->create([
        'email' => 'existing@stayfinder.example.test',
        'phone_number' => '+251900001002',
        'role' => UserRole::CLIENT,
    ]);
    $before = $existing->fresh()->getRawOriginal();

    cp08BootstrapInputs($this, email: $email, phone: $phone)->assertExitCode(1)->run();

    expect(User::count())->toBe(1)
        ->and($existing->fresh()->getRawOriginal())->toBe($before);
})->with([
    ['existing@stayfinder.example.test', '+251900001001'],
    ['EXISTING@stayfinder.example.test', '+251900001001'],
    ['initial-admin@stayfinder.example.test', '+251900001002'],
]);

it('CP08 bootstrap refuses to create another superadministrator', function () {
    $existing = User::factory()->create([
        'role' => UserRole::SUPERADMIN,
        'phone_number' => '+251900001003',
    ]);
    $before = $existing->fresh()->getRawOriginal();

    cp08BootstrapInputs($this)->assertExitCode(1)->run();

    expect(User::count())->toBe(1)
        ->and($existing->fresh()->getRawOriginal())->toBe($before);
});

it('CP08 bootstrap rolls back a failed account creation and returns failure', function () {
    User::created(function () {
        throw new RuntimeException('Injected bootstrap write failure.');
    });

    cp08BootstrapInputs($this)
        ->expectsOutput('Bootstrap failed; no changes committed.')
        ->assertExitCode(1)->run();

    expect(User::count())->toBe(0);
});
