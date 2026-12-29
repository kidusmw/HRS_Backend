<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

// Disposable CI only. Never accept arbitrary database endpoints or credentials.
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

function verifyProbe(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

$mode = $argv[1] ?? '';
verifyProbe(getenv('GITHUB_ACTIONS') === 'true' && app()->environment('testing'), 'CI guard failed');
verifyProbe(in_array($mode, ['direct-fields', 'direct-url', 'pool-url', 'pool-no-tls'], true), 'Unknown probe');
verifyProbe(config('database.default') === 'pgsql', 'Expected pgsql');

$connection = DB::connection();
$cfg = $connection->getConfig();
$port = str_starts_with($mode, 'pool-') ? '16432' : '5432';
$ssl = $mode === 'pool-no-tls' ? 'disable' : 'require';
verifyProbe(
    $cfg['driver'] === 'pgsql' && $cfg['host'] === '127.0.0.1' && (string) $cfg['port'] === $port
    && $cfg['database'] === 'hrs_db02_ci' && $cfg['username'] === 'hrs_db02_ci'
    && $cfg['password'] === 'ci-only-disposable' && $cfg['sslmode'] === $ssl,
    'Resolved connection not authorized'
);

if ($mode === 'pool-no-tls') {
    try {
        $connection->getPdo();
    } catch (PDOException $exception) {
        // The positive TLS pool control must already have passed; require TLS-specific refusal.
        verifyProbe(str_contains(strtolower($exception->getMessage()), 'ssl') || str_contains(strtolower($exception->getMessage()), 'tls'), 'Unexpected connection refusal');

        echo "PASS E04: pool refuses non-TLS client\n";
        exit(0);
    }
    throw new RuntimeException('Pool unexpectedly accepted non-TLS client');
}

$row = $connection->selectOne('SELECT current_database() AS db, current_user AS usr, current_schema() AS schema, pg_backend_pid() AS pid, (SELECT ssl FROM pg_stat_ssl WHERE pid=pg_backend_pid()) AS tls');
verifyProbe($row->db === 'hrs_db02_ci' && $row->usr === 'hrs_db02_ci' && $row->schema === 'public' && $row->tls === true, 'Database identity, schema or backend TLS mismatch');
verifyProbe($connection->getPdo()->getAttribute(PDO::ATTR_EMULATE_PREPARES) === false, 'Expected native PDO prepares');
verifyProbe((int) $connection->table('migrations')->count() === 38, 'Expected exact migrated schema');

$key = 'db02-e-'.$mode;
$connection->transaction(function () use ($connection, $key) {
    $connection->table('cache')->insert(['key' => $key, 'value' => 'committed', 'expiration' => 2147483647]);
});
verifyProbe($connection->table('cache')->where('key', $key)->value('value') === 'committed', 'Commit not visible');
try {
    $connection->transaction(function () use ($connection, $key) {
        $connection->table('cache')->where('key', $key)->update(['value' => 'rolled-back']);
        throw new RuntimeException('synthetic rollback');
    });
    throw new LogicException('Expected rollback exception');
} catch (RuntimeException $exception) {
    verifyProbe($exception->getMessage() === 'synthetic rollback', 'Unexpected rollback error');
}
verifyProbe($connection->table('cache')->where('key', $key)->value('value') === 'committed', 'Rollback did not preserve value');
$connection->disconnect();
verifyProbe($connection->table('cache')->where('key', $key)->value('value') === 'committed', 'Reconnect read failed');
$connection->table('cache')->where('key', $key)->delete();
echo 'PASS '.$mode.': resolved target, backend TLS, native prepares, migrations, commit, rollback, reconnect; backend pid='.(int) $row->pid.PHP_EOL;
