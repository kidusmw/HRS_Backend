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
$mode = in_array($requestedMode, ['direct', 'pooled', 'wrong-ca', 'direct-compare', 'pooled-compare', 'direct-write', 'pooled-write'], true) ? $requestedMode : 'invalid';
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
    requireProbe(in_array($mode, ['direct', 'pooled', 'wrong-ca', 'direct-compare', 'pooled-compare', 'direct-write', 'pooled-write'], true), 'unknown mode');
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
    $host = str_starts_with($mode, 'pooled') ? $pooled : $direct;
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
    if (str_ends_with($mode, '-write')) {
        // Independent libpq client; no Laravel transaction state or PDO involved.
        // All SQL strings below use only internally generated hex keys and fixed literals.
        $psql = function (string $endpoint, string $sql) use ($parts, $direct, $pooled): array {
            requireProbe(in_array($endpoint, [$direct, $pooled], true), 'psql endpoint guard');
            $environment = array_replace(getenv(), [
                'PGHOST' => $endpoint,
                'PGPORT' => '5432',
                'PGDATABASE' => 'stayfinder_qualification',
                'PGUSER' => 'stayfinder_db02_e_ci',
                'PGPASSWORD' => rawurldecode($parts['pass']),
                'PGSSLMODE' => 'verify-full',
                'PGCONNECT_TIMEOUT' => '15',
                'PGOPTIONS' => '',
            ]);
            unset($environment['STAYFINDER_DB02_E_URL'], $environment['DB_URL'], $environment['PGSERVICE'], $environment['PGSERVICEFILE'], $environment['PGHOSTADDR']);
            $process = proc_open(['psql', '-X', '-w', '-qAt', '-v', 'ON_ERROR_STOP=1'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
            requireProbe(is_resource($process), 'psql launch failed');
            fwrite($pipes[0], $sql);
            fclose($pipes[0]);
            $output = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            // Never expose stderr, which can contain connection details.
            stream_get_contents($pipes[2]);
            fclose($pipes[2]);
            requireProbe(proc_close($process) === 0, 'psql command failed');

            return array_values(array_filter(explode("\n", trim($output)), static fn ($line) => $line !== ''));
        };
        $witness = function (string $endpoint, string $probeKey) use ($psql): bool {
            requireProbe(preg_match('/^[a-z0-9-]+$/D', $probeKey) === 1, 'synthetic key guard');
            $result = $psql($endpoint, "SELECT count(*) FROM db02_e_qualification.connection_probe WHERE probe_key='$probeKey' AND probe_value='committed';");

            return $result === ['1'];
        };
        // Fresh PDO, no Laravel connector or SET. Isolate execution, cursor close
        // and destruction with simple-query sentinels that create no PDOStatement.
        $newPdo = static fn () => new PDO(
            "pgsql:host={$host};port=5432;dbname=stayfinder_qualification;sslmode=verify-full",
            rawurldecode($parts['user']),
            rawurldecode($parts['pass']),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
        );
        foreach (['release', 'explicit'] as $lifecycle) {
            $raw = null;
            try {
                $begin('fresh_'.$lifecycle);
                $raw = $newPdo();
                $pass(['php' => PHP_VERSION, 'libpq' => $raw->getAttribute(PDO::ATTR_CLIENT_VERSION),
                    'disable_prepares' => $raw->getAttribute(PDO::PGSQL_ATTR_DISABLE_PREPARES)]);
                $begin('execute_'.$lifecycle);
                $raw->beginTransaction();
                // PHP 8.3 names the first prepared statement on this handle pdo_stmt_00000001.
                $probe = $raw->prepare("SELECT CAST(? AS int), EXISTS (SELECT FROM pg_prepared_statements WHERE name='pdo_stmt_00000001' AND statement=current_query())");
                $probe->execute([42]);
                $row = $probe->fetch(PDO::FETCH_NUM);
                requireProbe($row[0] === 42, 'parameter round trip failed');
                $probe->closeCursor();
                $raw->exec('SELECT 1');
                $pass(['client_name_visible' => $row[1]]);
                if ($lifecycle === 'explicit') {
                    // Surface the result of the same SQL that PHP 8.3 discards
                    // in pgsql_stmt_dtor. Never target other clients' names.
                    $begin('explicit_deallocate');
                    $raw->exec('DEALLOCATE pdo_stmt_00000001');
                    $pass();
                } else {
                    $begin('after_release');
                    unset($probe);
                    $raw->exec('SELECT 1');
                    $pass();
                }
            } catch (Throwable $exception) {
                $failure ??= $exception;
                probeEvent($mode, $stage, 'fail', probeFailure($exception));
            } finally {
                if ($raw?->inTransaction()) {
                    $raw->rollBack();
                }
                unset($probe, $raw);
            }
        }
        foreach (['laravel', 'pdo', 'psql'] as $writer) {
            $probeKey = $key.'-'.$writer;
            $txid = null;
            $affected = null;
            $inside = null;
            $returned = null;
            try {
                $begin('write_'.$writer);
                if ($writer === 'laravel') {
                    $connection->transaction(function () use ($connection, $table, $probeKey, &$txid, &$affected, &$inside, &$returned) {
                        $txid = (string) $connection->selectOne('SELECT pg_current_xact_id()::text AS xid')->xid;
                        $affected = $connection->affectingStatement('INSERT INTO db02_e_qualification.connection_probe (probe_key, probe_value) VALUES (?, ?)', [$probeKey, 'committed']);
                        $inside = $connection->table($table)->where('probe_key', $probeKey)->value('probe_value') === 'committed';
                        $returned = null;
                    });
                } elseif ($writer === 'pdo') {
                    $pdo = $newPdo();
                    requireProbe($pdo->beginTransaction(), 'raw PDO begin failed');
                    try {
                        $txid = (string) $pdo->query('SELECT pg_current_xact_id()::text')->fetchColumn();
                        $stmt = $pdo->prepare('INSERT INTO db02_e_qualification.connection_probe (probe_key, probe_value) VALUES (?, ?) RETURNING probe_value');
                        requireProbe($stmt->execute([$probeKey, 'committed']), 'raw PDO insert execute failed');
                        $returned = $stmt->fetchColumn() === 'committed';
                        $affected = $stmt->rowCount();
                        $stmt->closeCursor();
                        $stmt = $pdo->prepare('SELECT probe_value FROM db02_e_qualification.connection_probe WHERE probe_key = ?');
                        $stmt->execute([$probeKey]);
                        $inside = $stmt->fetchColumn() === 'committed';
                        $stmt->closeCursor();
                        requireProbe($pdo->commit(), 'raw PDO commit failed');
                    } catch (Throwable $exception) {
                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }
                        throw $exception;
                    }
                } else {
                    requireProbe(preg_match('/^[a-z0-9-]+$/D', $probeKey) === 1, 'synthetic key guard');
                    $lines = $psql($host, "BEGIN; SELECT pg_current_xact_id()::text; INSERT INTO db02_e_qualification.connection_probe (probe_key, probe_value) VALUES ('$probeKey', 'committed') RETURNING probe_value; SELECT count(*) FROM db02_e_qualification.connection_probe WHERE probe_key='$probeKey' AND probe_value='committed'; COMMIT;");
                    $txid = $lines[0] ?? null;
                    $returned = ($lines[1] ?? null) === 'committed';
                    $inside = ($lines[2] ?? null) === '1';
                }
                $pass(['affected_rows' => $affected, 'returning_matches' => $returned, 'visible_inside_transaction' => $inside, 'transaction_id' => is_string($txid) && ctype_digit($txid) ? $txid : null]);
                $begin('post_commit_'.$writer);
                $directVisible = $witness($direct, $probeKey);
                $pooledVisible = $witness($pooled, $probeKey);
                $transactionStatus = 'unavailable';
                if (is_string($txid) && ctype_digit($txid)) {
                    try {
                        $status = $psql($direct, "SELECT pg_xact_status('$txid'::xid8);");
                        $transactionStatus = in_array($status[0] ?? '', ['committed', 'aborted', 'in progress'], true) ? $status[0] : 'unknown';
                    } catch (Throwable) {
                        // Diagnostic only: lack of xid status is not proof of rollback.
                    }
                }
                $matched = $inside === true && $directVisible && $pooledVisible
                    && ($writer !== 'laravel' || $affected === 1)
                    && ($writer !== 'pdo' || ($returned === true && $affected === 1))
                    && ($writer !== 'psql' || $returned === true);
                probeEvent($mode, $stage, $matched ? 'pass' : 'fail', ['direct_visible' => $directVisible, 'pooled_visible' => $pooledVisible, 'transaction_status' => $transactionStatus]);
                if (! $matched) {
                    $failure ??= new Db02ProbeAssertion('write persistence mismatch');
                }
            } catch (Throwable $exception) {
                $failure ??= $exception;
                probeEvent($mode, $stage, 'fail', probeFailure($exception));
            } finally {
                try {
                    $begin('cleanup_'.$writer);
                    requireProbe(preg_match('/^[a-z0-9-]+$/D', $probeKey) === 1, 'synthetic key guard');
                    $psql($direct, "DELETE FROM db02_e_qualification.connection_probe WHERE probe_key='$probeKey';");
                    requireProbe(! $witness($direct, $probeKey) && ! $witness($pooled, $probeKey), 'cross endpoint cleanup failed');
                    $pass();
                } catch (Throwable $exception) {
                    $failure ??= $exception;
                    probeEvent($mode, $stage, 'fail', probeFailure($exception));
                }
            }
        }
        if ($failure !== null) {
            exit(1);
        }
        echo 'PASS Neon '.$mode.': independent write persistence and cleanup'.PHP_EOL;
        exit(0);
    }
    try {
        $begin('insert_commit');
        $connection->transaction(fn () => $connection->table($table)->insert(['probe_key' => $key, 'probe_value' => 'committed']));
        $pass();
        if (str_ends_with($mode, '-compare')) {
            // Independent direct witness: same restricted role, known direct host, verified TLS.
            $directUrl = 'postgresql://'.$parts['user'].':'.$parts['pass'].'@'.$direct.':5432/stayfinder_qualification?sslmode=verify-full';
            config(['database.connections.db02_witness' => array_replace(config('database.connections.pgsql'), ['url' => $directUrl])]);
            $witness = DB::connection('db02_witness');
            $witnessConfig = $witness->getConfig();
            requireProbe($witnessConfig['host'] === $direct && $witnessConfig['database'] === 'stayfinder_qualification'
                && $witnessConfig['username'] === 'stayfinder_db02_e_ci' && $witnessConfig['sslmode'] === 'verify-full', 'witness target mismatch');
            $sql = 'SELECT probe_value FROM db02_e_qualification.connection_probe WHERE probe_key = ?';
            $missing = $key.'-missing';
            $classify = static function (mixed $value): string {
                return match (true) {
                    $value === 'committed' => 'expected',
                    $value === false => 'false_no_row',
                    $value === null => 'null',
                    is_string($value) => 'unexpected_string',
                    default => 'unexpected_type',
                };
            };
            $check = function (string $label, callable $read, string $absent) use ($mode, $key, $missing, $classify, &$failure): void {
                probeEvent($mode, $label, 'start');
                try {
                    $positive = $classify($read($key));
                    $negative = $classify($read($missing));
                    $matched = $positive === 'expected' && $negative === $absent;
                    probeEvent($mode, $label, $matched ? 'pass' : 'fail', ['positive' => $positive, 'negative' => $negative]);
                    if (! $matched) {
                        $failure ??= new Db02ProbeAssertion('comparison mismatch');
                    }
                } catch (Throwable $exception) {
                    probeEvent($mode, $label, 'fail', probeFailure($exception));
                    $failure ??= $exception;
                }
            };
            $check('direct_witness', fn ($value) => $witness->table($table)->where('probe_key', $value)->value('probe_value'), 'null');
            $check('query_builder', fn ($value) => $connection->transaction(fn () => $connection->table($table)->where('probe_key', $value)->value('probe_value')), 'null');
            // Keep raw PDO outside/inside transaction cases distinct.
            $check('native_outside_prepare', function ($value) use ($connection, $pdo, $sql) {
                $statement = $pdo->prepare($sql);

                return $connection->transaction(function () use ($statement, $value) {
                    $statement->execute([$value]);
                    $result = $statement->fetchColumn();
                    $statement->closeCursor();

                    return $result;
                });
            }, 'false_no_row');
            $check('native_inside_prepare', fn ($value) => $connection->transaction(function () use ($pdo, $sql, $value) {
                $statement = $pdo->prepare($sql);
                $statement->execute([$value]);
                $result = $statement->fetchColumn();
                $statement->closeCursor();

                return $result;
            }), 'false_no_row');
            $check('native_explicit_bind', fn ($value) => $connection->transaction(function () use ($pdo, $sql, $value) {
                $statement = $pdo->prepare($sql);
                $statement->bindValue(1, $value, PDO::PARAM_STR);
                $statement->execute();
                $result = $statement->fetchColumn();
                $statement->closeCursor();

                return $result;
            }), 'false_no_row');
            // Diagnostic only. Restore original PDO settings even on failure.
            $check('emulated_prepare', function ($value) use ($connection, $pdo, $sql) {
                $previous = $pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES);
                try {
                    requireProbe($pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, true), 'cannot enable diagnostic emulation');

                    return $connection->transaction(function () use ($pdo, $sql, $value) {
                        $statement = $pdo->prepare($sql);
                        $statement->bindValue(1, $value, PDO::PARAM_STR);
                        $statement->execute();
                        $result = $statement->fetchColumn();
                        $statement->closeCursor();

                        return $result;
                    });
                } finally {
                    $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, $previous);
                }
            }, 'false_no_row');
            // Laravel and PDO should reference the same handle unless a reconnect occurred.
            $begin('pdo_handle_identity');
            requireProbe($connection->getPdo() === $pdo && $pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES) === false, 'PDO handle changed or emulation not restored');
            $pass();
            $witness->disconnect();
        } else {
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
        }
    } catch (Throwable $exception) {
        $failure ??= $exception;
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
    if (str_ends_with($mode, '-compare')) {
        echo 'PASS Neon '.$mode.': query comparisons and cleanup'.PHP_EOL;
    } else {
        echo 'PASS Neon '.$mode.': verify-full, identity, scoped role, native prepared statement reuse, commit/rollback/reconnect/cleanup; backend pid='.(int) $identity->pid.PHP_EOL;
    }
} catch (Throwable $exception) {
    // Do not emit URL, username/password pairs, stack trace, SQL or raw exceptions.
    probeEvent($mode, $stage, 'fail', probeFailure($exception));
    exit(1);
}
