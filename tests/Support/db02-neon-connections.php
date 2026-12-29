<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

class Db02ProbeAssertion extends RuntimeException {}

function requireProbe(bool $condition, string $message): void
{
    if (! $condition) {
        throw new Db02ProbeAssertion($message);
    }
}

function probeEvent(string $mode, string $stage, string $event, array $details = []): void
{
    echo 'DB02_NEON '.json_encode([
        'mode' => $mode,
        'stage' => $stage,
        'event' => $event,
        ...$details,
    ], JSON_THROW_ON_ERROR).PHP_EOL;
}

// Classify, never serialize exception messages, connection settings, SQL or bind values.
function probeFailure(Throwable $error): array
{
    $chain = [];
    for ($item = $error; $item !== null && count($chain) < 6; $item = $item->getPrevious()) {
        $entry = ['class' => get_class($item)];
        if ($item instanceof Db02ProbeAssertion) {
            // Only literal assertion messages in this file are emitted.
            $entry['assertion'] = $item->getMessage();
        }
        if ($item instanceof PDOException) {
            $state = $item->errorInfo[0] ?? (string) $item->getCode();
            if (is_string($state) && preg_match('/^[0-9A-Z]{5}$/D', $state) === 1) {
                $entry['sqlstate'] = $state;
            }
        }
        foreach ([
            'prepared_statement_missing' => '/prepared statement .* does not exist/i',
            'prepared_statement_duplicate' => '/prepared statement .* already exists/i',
            'prepared_statement_unsupported' => '/prepared statement.*not supported|unsupported.*prepared statement/i',
            'bind_parameter_mismatch' => '/bind message supplies|invalid parameter number/i',
            'transaction_aborted' => '/current transaction is aborted/i',
            'transaction_missing' => '/no active transaction|there is no transaction/i',
            'certificate_verification' => '/certificate verify failed|certificate verification failed|certificate validation failed|unable to get local issuer certificate|self.signed certificate/i',
            'connection_closed' => '/server closed the connection|connection.*closed|broken pipe/i',
        ] as $category => $pattern) {
            if (preg_match($pattern, $item->getMessage()) === 1) {
                $entry['category'] = $category;
                break;
            }
        }
        $chain[] = $entry;
    }

    return ['errors' => $chain];
}

$requestedMode = $argv[1] ?? '';
$mode = in_array($requestedMode, ['direct', 'pooled', 'wrong-ca'], true) ? $requestedMode : 'invalid';
$stage = 'guard';
$begin = function (string $next) use ($mode, &$stage): void {
    $stage = $next;
    probeEvent($mode, $stage, 'start');
};
$pass = function (array $details = []) use ($mode, &$stage): void {
    probeEvent($mode, $stage, 'pass', $details);
};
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

    $pass();
    $begin('tls_authentication');
    if ($mode === 'wrong-ca') {
        try {
            $connection->getPdo();
        } catch (PDOException $exception) {
            // Never print exception text: it may include connection details.
            requireProbe(preg_match('/certificate verify failed|certificate verification failed|certificate validation failed|unable to get local issuer certificate|self.signed certificate/i', $exception->getMessage()) === 1, 'unexpected TLS refusal');
            $pass(['category' => 'certificate_verification']);
            echo "PASS Neon rejects unrelated CA under verify-full\n";
            exit(0);
        }
        throw new RuntimeException('untrusted certificate accepted');
    }
    $pdo = $connection->getPdo();
    $pass();
    $begin('identity');
    $identity = $connection->selectOne('SELECT current_database() AS db, current_user AS usr, pg_backend_pid() AS pid, current_setting(\'server_version_num\') AS version');
    requireProbe($identity->db === 'stayfinder_qualification' && $identity->usr === 'stayfinder_db02_e_ci' && (int) $identity->version >= 160000 && (int) $identity->version < 170000, 'identity mismatch');
    requireProbe($pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES) === false, 'native prepares not configured');
    $pass(['backend_pid' => (int) $identity->pid, 'server_version_num' => (int) $identity->version]);
    $begin('privileges');
    $privileges = $connection->selectOne("SELECT has_schema_privilege(current_user,'db02_e_qualification','USAGE') AS allowed, has_schema_privilege(current_user,'db02_e_qualification','CREATE') AS can_create, has_schema_privilege(current_user,'db00_r04','USAGE') AS old_schema, pg_has_role(current_user,'neon_superuser','MEMBER') AS admin");
    requireProbe($privileges->allowed === true && $privileges->can_create === false && $privileges->old_schema === false && $privileges->admin === false, 'role not scoped');

    $key = 'db02-e-'.$mode.'-'.bin2hex(random_bytes(12));
    $table = 'db02_e_qualification.connection_probe';
    $pass();
    $failure = null;
    try {
        $begin('insert_commit');
        $connection->transaction(fn () => $connection->table($table)->insert(['probe_key' => $key, 'probe_value' => 'committed']));
        $pass();
        $begin('native_prepare');
        $statement = $pdo->prepare('SELECT probe_value FROM db02_e_qualification.connection_probe WHERE probe_key = ?');
        requireProbe($statement instanceof PDOStatement, 'native prepare returned no statement');
        $pass();
        for ($i = 0; $i < 3; $i++) {
            $iteration = $i + 1;
            $begin('prepared_transaction_'.$iteration);
            $connection->transaction(function () use ($statement, $key, $begin, $pass, $iteration) {
                $begin('prepared_execute_'.$iteration);
                requireProbe($statement->execute([$key]), 'prepared execute returned false');
                $pass();
                $begin('prepared_fetch_'.$iteration);
                requireProbe($statement->fetchColumn() === 'committed', 'prepared read mismatch');
                $pass();
                $begin('prepared_close_'.$iteration);
                $statement->closeCursor();
                $pass();
                $begin('prepared_commit_'.$iteration);
            });
            $pass();
        }
        $begin('rollback_transaction');
        // Match the exact synthetic exception object, not its message or base class.
        $sentinel = new RuntimeException('synthetic rollback');
        try {
            $connection->transaction(function () use ($connection, $key, $table, $begin, $pass, $sentinel) {
                $begin('rollback_update');
                $connection->table($table)->where('probe_key', $key)->update(['probe_value' => 'rollback']);
                $pass();
                $begin('rollback_unwind');
                throw $sentinel;
            });
            throw new Db02ProbeAssertion('expected rollback');
        } catch (Throwable $exception) {
            if ($exception !== $sentinel) {
                throw $exception;
            }
        }
        $pass();
        $begin('disconnect');
        $connection->disconnect();
        $pass();
        $begin('reconnect_read');
        requireProbe($connection->table($table)->where('probe_key', $key)->value('probe_value') === 'committed', 'reconnect or rollback failed');
        $pass();
    } catch (Throwable $exception) {
        $failure = $exception;
        probeEvent($mode, $stage, 'fail', probeFailure($exception));
    } finally {
        // Report cleanup separately; never replace an earlier diagnostic.
        try {
            $begin('cleanup_delete');
            $connection->table($table)->where('probe_key', $key)->delete();
            $pass();
            $begin('cleanup_verify');
            requireProbe(! $connection->table($table)->where('probe_key', $key)->exists(), 'fixture cleanup failed');
            $pass();
        } catch (Throwable $exception) {
            probeEvent($mode, $stage, 'fail', probeFailure($exception));
            $failure ??= $exception;
        }
    }
    if ($failure !== null) {
        exit(1);
    }
    echo 'PASS Neon '.$mode.': verify-full, identity, scoped role, native prepared statement reuse, commit/rollback/reconnect/cleanup; backend pid='.(int) $identity->pid.PHP_EOL;
} catch (Throwable $exception) {
    // Do not emit URL, username/password pairs, stack trace, SQL or raw exceptions.
    probeEvent($mode, $stage, 'fail', probeFailure($exception));
    exit(1);
}
