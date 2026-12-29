<?php

use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

function requireProbe(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

$mode = $argv[1] ?? '';
$stage = 'guard';
try {
    requireProbe(getenv('GITHUB_ACTIONS') === 'true' && app()->environment('testing'), 'CI only');
    requireProbe(in_array($mode, ['direct', 'pooled', 'wrong-ca'], true), 'unknown mode');
    $url = getenv('STAYFINDER_DB02_E_URL');
    requireProbe(is_string($url) && $url !== '', 'missing isolated qualification secret');
    $parts = parse_url($url);
    $direct = 'ep-calm-dust-bn2clllo.c-10.us-east-2.aws.neon.tech';
    $pooled = 'ep-calm-dust-bn2clllo-pooler.c-10.us-east-2.aws.neon.tech';
    requireProbe(is_array($parts) && in_array($parts['scheme'] ?? '', ['postgres', 'postgresql'], true)
        && ($parts['host'] ?? '') === $direct
        && ($parts['port'] ?? 5432) === 5432
        && ($parts['path'] ?? '') === '/stayfinder_qualification'
        && rawurldecode($parts['user'] ?? '') === 'stayfinder_db02_e_ci'
        && ! empty($parts['pass']), 'unexpected qualification target');

    // Preserve the URL-encoded user/password, replace only the verified host and query.
    $host = $mode === 'pooled' ? $pooled : $direct;
    $secureUrl = 'postgresql://'.$parts['user'].':'.$parts['pass'].'@'.$host.':5432/stayfinder_qualification?sslmode=verify-full';
    config(['database.default' => 'pgsql', 'database.connections.pgsql.url' => $secureUrl, 'database.connections.pgsql.sslmode' => 'verify-full']);
    DB::purge('pgsql');
    $connection = DB::connection('pgsql');
    $cfg = $connection->getConfig();
    requireProbe($cfg['host'] === $host && $cfg['database'] === 'stayfinder_qualification'
        && $cfg['username'] === 'stayfinder_db02_e_ci' && $cfg['sslmode'] === 'verify-full', 'resolved target mismatch');
    requireProbe(is_readable(getenv('PGSSLROOTCERT') ?: '') && getenv('PGCHANNELBINDING') === 'require', 'missing trust or channel binding configuration');

    $stage = 'TLS authentication';
    if ($mode === 'wrong-ca') {
        try {
            $connection->getPdo();
        } catch (PDOException $exception) {
            // Never print exception text: it may include connection details.
            requireProbe(preg_match('/certificate verify failed|certificate verification failed|certificate validation failed|unable to get local issuer certificate|self.signed certificate/i', $exception->getMessage()) === 1, 'unexpected TLS refusal');
            echo "PASS Neon rejects unrelated CA under verify-full\n";
            exit(0);
        }
        throw new RuntimeException('untrusted certificate accepted');
    }
    $pdo = $connection->getPdo();
    $stage = 'identity';
    $identity = $connection->selectOne('SELECT current_database() AS db, current_user AS usr, pg_backend_pid() AS pid, current_setting(\'server_version_num\') AS version');
    requireProbe($identity->db === 'stayfinder_qualification' && $identity->usr === 'stayfinder_db02_e_ci' && (int) $identity->version >= 160000 && (int) $identity->version < 170000, 'identity mismatch');
    requireProbe($pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES) === false, 'native prepares not configured');
    $stage = 'privileges';
    $privileges = $connection->selectOne("SELECT has_schema_privilege(current_user,'db02_e_qualification','USAGE') AS allowed, has_schema_privilege(current_user,'db02_e_qualification','CREATE') AS can_create, has_schema_privilege(current_user,'db00_r04','USAGE') AS old_schema, pg_has_role(current_user,'neon_superuser','MEMBER') AS admin");
    requireProbe($privileges->allowed === true && $privileges->can_create === false && $privileges->old_schema === false && $privileges->admin === false, 'role not scoped');

    $key = 'db02-e-'.$mode.'-'.bin2hex(random_bytes(12));
    $table = 'db02_e_qualification.connection_probe';
    $stage = 'transactions and prepared statements';
    try {
        $connection->transaction(fn () => $connection->table($table)->insert(['probe_key' => $key, 'probe_value' => 'committed']));
        $statement = $pdo->prepare('SELECT probe_value FROM db02_e_qualification.connection_probe WHERE probe_key = ?');
        for ($i = 0; $i < 3; $i++) {
            $connection->transaction(function () use ($statement, $key) {
                $statement->execute([$key]);
                requireProbe($statement->fetchColumn() === 'committed', 'prepared read mismatch');
                $statement->closeCursor();
            });
        }
        try {
            $connection->transaction(function () use ($connection, $key, $table) {
                $connection->table($table)->where('probe_key', $key)->update(['probe_value' => 'rollback']);
                throw new RuntimeException('synthetic rollback');
            });
            throw new LogicException('expected rollback');
        } catch (RuntimeException $exception) {
            requireProbe($exception->getMessage() === 'synthetic rollback', 'unexpected transaction failure');
        }
        $connection->disconnect();
        requireProbe($connection->table($table)->where('probe_key', $key)->value('probe_value') === 'committed', 'reconnect or rollback failed');
    } finally {
        $connection->table($table)->where('probe_key', $key)->delete();
        requireProbe(! $connection->table($table)->where('probe_key', $key)->exists(), 'fixture cleanup failed');
    }
    echo 'PASS Neon '.$mode.': verify-full, identity, scoped role, native prepared statement reuse, commit/rollback/reconnect/cleanup; backend pid='.(int) $identity->pid.PHP_EOL;
} catch (Throwable $exception) {
    // Do not emit URL, username/password pairs, stack trace, SQL or raw exceptions.
    fwrite(STDERR, 'FAIL Neon probe at '.$stage.' ('.get_class($exception).')'.PHP_EOL);
    exit(1);
}
