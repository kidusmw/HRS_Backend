<?php

use Tests\Support\DisposableDatabaseGuard;

function db02DisposableConfig(): array
{
    return [
        'driver' => 'pgsql', 'host' => '127.0.0.1', 'port' => '5432',
        'database' => 'hrs_db02_ci', 'username' => 'hrs_db02_ci',
        'password' => 'ci-only-disposable', 'url' => null, 'search_path' => 'public',
    ];
}

it('DB02-F2 permits only the explicit disposable PostgreSQL and historical MySQL profiles', function () {
    DisposableDatabaseGuard::assertConfiguration('testing', 'pgsql', db02DisposableConfig());
    DisposableDatabaseGuard::assertConfiguration('testing', 'mysql', [
        'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => '3306',
        'database' => 'hrs_ci', 'username' => 'hrs_ci', 'password' => 'ci-only-password',
        'url' => '', 'unix_socket' => '',
    ]);
    expect(true)->toBeTrue();
});

it('DB02-F2 rejects unsafe targets without attempting a database connection', function (array $override) {
    expect(fn () => DisposableDatabaseGuard::assertConfiguration('testing', 'pgsql', array_replace(db02DisposableConfig(), $override)))
        ->toThrow(RuntimeException::class, DisposableDatabaseGuard::ERROR);
})->with([
    'URL override' => [['url' => 'postgresql://synthetic:synthetic@127.0.0.1:1/other']],
    'host' => [['host' => 'example.invalid']],
    'host array' => [['host' => ['127.0.0.1', 'example.invalid']]],
    'port' => [['port' => '6432']],
    'database' => [['database' => 'not_disposable']],
    'username' => [['username' => 'owner']],
    'password' => [['password' => 'not-disposable']],
    'read override' => [['read' => ['host' => 'example.invalid']]],
    'write override' => [['write' => ['host' => 'example.invalid']]],
    'socket' => [['unix_socket' => '/tmp/synthetic.sock']],
    'pool profile' => [['search_path' => null]],
    'driver' => [['driver' => 'mysql']],
]);

it('DB02-F2 rejects non-testing environments and retired engines', function () {
    expect(fn () => DisposableDatabaseGuard::assertConfiguration('production', 'pgsql', db02DisposableConfig()))
        ->toThrow(RuntimeException::class, DisposableDatabaseGuard::ERROR)
        ->and(fn () => DisposableDatabaseGuard::assertConfiguration('testing', 'sqlite', db02DisposableConfig()))
        ->toThrow(RuntimeException::class, DisposableDatabaseGuard::ERROR);
});
