<?php

namespace Tests\Support;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class DisposableDatabaseGuard
{
    public const ERROR = 'Unsafe test database target; use the documented disposable database.';

    // Validate before obtaining a PDO handle. Never include credentials or URLs in errors.
    public static function assertConfiguration(string $environment, string $name, array $config): void
    {
        $targets = [
            'pgsql' => ['5432', 'hrs_db02_ci', 'hrs_db02_ci', 'ci-only-disposable'],
            'mysql' => ['3306', 'hrs_ci', 'hrs_ci', 'ci-only-password'],
        ];
        if ($environment !== 'testing' || isset($targets[$name]) === false) {
            throw new RuntimeException(self::ERROR);
        }

        [$port, $database, $username, $password] = $targets[$name];
        if (($config['driver'] ?? null) !== $name
            || ($config['host'] ?? null) !== '127.0.0.1'
            || (string) ($config['port'] ?? '') !== $port
            || ($config['database'] ?? null) !== $database
            || ($config['username'] ?? null) !== $username
            || ($config['password'] ?? null) !== $password
            || empty($config['url']) === false || empty($config['unix_socket']) === false
            || array_key_exists('read', $config) || array_key_exists('write', $config)
            || ($name === 'pgsql' && ($config['search_path'] ?? null) !== 'public')) {
            throw new RuntimeException(self::ERROR);
        }
    }

    public static function assertSafe(Application $app): void
    {
        $name = $app['config']->get('database.default');
        if (is_string($name) === false) {
            throw new RuntimeException(self::ERROR);
        }

        $config = $app['config']->get('database.connections.'.$name);
        if (is_array($config) === false) {
            throw new RuntimeException(self::ERROR);
        }

        self::assertConfiguration($app->environment(), $name, $config);
        // libpq environment variables must not override the approved network target.
        foreach (['PGHOSTADDR', 'PGSERVICE', 'PGSERVICEFILE', 'PGOPTIONS'] as $variable) {
            if ($name === 'pgsql' && getenv($variable) !== false && getenv($variable) !== '') {
                throw new RuntimeException(self::ERROR);
            }
        }

        $connection = DB::connection($name);
        self::assertConfiguration($app->environment(), $name, $connection->getConfig());

        // Read-only identity check on the actual write handle, before any schema reset.
        $identity = $name === 'pgsql'
            ? $connection->selectOne('SELECT current_database() AS db, current_user AS usr, current_schema() AS schema', [], false)
            : $connection->selectOne("SELECT DATABASE() AS db, SUBSTRING_INDEX(CURRENT_USER(), '@', 1) AS usr", [], false);
        if ($identity === null || $identity->db !== $config['database'] || $identity->usr !== $config['username']
            || ($name === 'pgsql' && $identity->schema !== 'public')) {
            throw new RuntimeException(self::ERROR);
        }
    }
}
