<?php

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

function cp08PreservationBootstrap($test)
{
    $connection = DB::connection();
    $target = sprintf('%s | %s | %s', $connection->getDriverName(), $connection->getConfig('host') ?: 'local', $connection->getDatabaseName());

    return $test->artisan('stayfinder:bootstrap')
        ->expectsConfirmation('Initialize the database '.$target.'?', 'yes');
}

it('CP08 bootstrap rejects malformed identity before requesting secrets', function (string $name, string $email, string $phone) {
    cp08PreservationBootstrap($this)
        ->expectsQuestion('Administrator name', $name)
        ->expectsQuestion('Administrator email', $email)
        ->expectsQuestion('Administrator phone (E.164)', $phone)
        ->expectsOutput('Invalid administrator identity.')
        ->assertExitCode(1)->run();

    expect(User::count())->toBe(0);
})->with([
    ['', 'initial-admin@stayfinder.example.test', '+251900001001'],
    ['Initial Administrator', 'not-an-email', '+251900001001'],
    ['Initial Administrator', 'initial-admin@stayfinder.example.test', '0900001001'],
]);

it('CP08 bootstrap refuses to reactivate or verify an existing privileged identity', function (array $state) {
    $existing = User::factory()->create(array_merge([
        'email' => 'initial-admin@stayfinder.example.test',
        'phone_number' => '+251900001001',
        'role' => UserRole::SUPERADMIN,
    ], $state));
    $before = $existing->fresh()->getRawOriginal();

    cp08PreservationBootstrap($this)
        ->expectsQuestion('Administrator name', 'Initial Administrator')
        ->expectsQuestion('Administrator email', 'initial-admin@stayfinder.example.test')
        ->expectsQuestion('Administrator phone (E.164)', '+251900001001')
        ->expectsQuestion('Administrator password', 'Fixture-only-Long-Phrase-42!')
        ->expectsQuestion('Confirm administrator password', 'Fixture-only-Long-Phrase-42!')
        ->expectsConfirmation('Have you independently verified control of this email address?', 'yes')
        ->assertExitCode(1)->run();

    expect(User::count())->toBe(1)
        ->and($existing->fresh()->getRawOriginal())->toBe($before);
})->with([
    'inactive' => [['active' => false]],
    'unverified' => [['email_verified_at' => null]],
]);

it('CP08 bootstrap does not disclose raw exception material on failure', function () {
    User::created(function () {
        throw new RuntimeException('synthetic-sensitive-database-binding');
    });

    cp08PreservationBootstrap($this)
        ->expectsQuestion('Administrator name', 'Initial Administrator')
        ->expectsQuestion('Administrator email', 'initial-admin@stayfinder.example.test')
        ->expectsQuestion('Administrator phone (E.164)', '+251900001001')
        ->expectsQuestion('Administrator password', 'Fixture-only-Long-Phrase-42!')
        ->expectsQuestion('Confirm administrator password', 'Fixture-only-Long-Phrase-42!')
        ->expectsConfirmation('Have you independently verified control of this email address?', 'yes')
        ->expectsOutput('Bootstrap failed; no changes committed.')
        ->doesntExpectOutputToContain('synthetic-sensitive-database-binding')
        ->doesntExpectOutputToContain('Fixture-only-Long-Phrase-42!')
        ->assertExitCode(1)->run();

    expect(User::count())->toBe(0);
});

it('CP08 bootstrap command rejects noninteractive use before connecting to an invalid database', function () {
    $previous = config('database.default');
    config(['database.default' => 'cp08-unconfigured-connection']);

    try {
        expect(Artisan::call('stayfinder:bootstrap', ['--no-interaction' => true]))->toBe(1)
            ->and(Artisan::output())->toContain('requires interactive confirmation');
    } finally {
        config(['database.default' => $previous]);
    }
});
