<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Throwable;

class BootstrapStayFinder extends Command
{
    protected $signature = 'stayfinder:bootstrap';

    protected $description = 'Initialize the first superadministrator interactively';

    public function handle(): int
    {
        if (! $this->input->isInteractive()) {
            $this->error('Bootstrap requires interactive confirmation and hidden credential input.');

            return self::FAILURE;
        }

        try {
            $connection = DB::connection();
            $driver = $connection->getDriverName();
            $database = $connection->getDatabaseName();
            $host = $connection->getConfig('host') ?: 'local';

            // Only disposable in-memory test databases may exercise the non-PostgreSQL path.
            if ($driver !== 'pgsql' && ! ($driver === 'sqlite' && $database === ':memory:' && app()->environment('testing'))) {
                $this->error('Bootstrap requires PostgreSQL.');

                return self::FAILURE;
            }

            // Never print the URL, DSN, username or password. Reject ambiguous targets.
            if (! is_string($host) || ! preg_match('/\A[a-zA-Z0-9_.:\-\[\]]+\z/', $host)
                || ! is_string($database) || ! preg_match('/\A[a-zA-Z0-9_.:\-]+\z/', $database)) {
                $this->error('Unable to display an unambiguous database target safely.');

                return self::FAILURE;
            }

            $target = sprintf('%s | %s | %s', $driver, $host, $database);
            if (! $this->confirm('Initialize the database '.$target.'?')) {
                $this->error('Bootstrap cancelled.');

                return self::FAILURE;
            }

            $name = trim((string) $this->ask('Administrator name'));
            $email = strtolower(trim((string) $this->ask('Administrator email')));
            $phone = trim((string) $this->ask('Administrator phone (E.164)'));

            if ($name === '' || mb_strlen($name) > 255 || preg_match('/[\x00-\x1f\x7f]/', $name)
                || strlen($email) > 255 || ! filter_var($email, FILTER_VALIDATE_EMAIL)
                || ! preg_match('/\A\+[1-9][0-9]{7,14}\z/', $phone)) {
                $this->error('Invalid administrator identity.');

                return self::FAILURE;
            }

            // Disable Symfony's visible-input fallback if hidden input is unavailable.
            $password = $this->secret('Administrator password', false);
            $confirmation = $this->secret('Confirm administrator password', false);

            if (! is_string($password) || ! is_string($confirmation)
                || ! $this->validPassword($password) || ! hash_equals($password, $confirmation)) {
                $this->error('Password must match and contain 16–72 bytes, upper and lower case letters, a number and a symbol.');

                return self::FAILURE;
            }

            if (! $this->confirm('Have you independently verified control of this email address?')) {
                $this->error('Email ownership attestation is required.');

                return self::FAILURE;
            }

            $result = $connection->transaction(function () use ($connection, $name, $email, $phone, $password): string {
                return $this->createInitialAdministrator($connection, $name, $email, $phone, $password);
            });
        } catch (Throwable) {
            // Database exceptions can contain SQL bindings and credential material.
            // Do not expose exception text, stack traces or submitted values.
            $this->error('Bootstrap failed; no changes committed.');

            return self::FAILURE;
        }

        if ($result === 'conflict') {
            $this->error('Bootstrap conflicts with an existing account or another initialization.');

            return self::FAILURE;
        }

        $this->info($result === 'existing'
            ? 'Initial superadministrator already exists; no changes made.'
            : 'Initial superadministrator created.');

        return self::SUCCESS;
    }

    private function validPassword(string $password): bool
    {
        return strlen($password) >= 16 && strlen($password) <= 72
            && ! preg_match('/[\x00-\x1f\x7f]/', $password)
            && preg_match('/[A-Z]/', $password)
            && preg_match('/[a-z]/', $password)
            && preg_match('/[0-9]/', $password)
            && preg_match('/[^a-zA-Z0-9\s]/', $password);
    }

    private function createInitialAdministrator(Connection $connection, string $name, string $email, string $phone, #[\SensitiveParameter] string $password): string
    {
        if ($connection->getDriverName() === 'pgsql') {
            // Transaction-scoped lock serializes cooperating bootstrap invocations.
            // Fail rather than wait indefinitely when another operator is initializing.
            $lock = $connection->selectOne('SELECT pg_try_advisory_xact_lock(1937006963, 1) AS acquired', [], false);
            if (! in_array($lock?->acquired, [true, 1, '1', 't', 'true'], true)) {
                return 'conflict';
            }
        }

        $matches = User::on($connection->getName())
            ->where(function ($query) use ($email, $phone) {
                $query->whereRaw('LOWER(email) = ?', [$email])
                    ->orWhere('phone_number', $phone)
                    ->orWhere('role', UserRole::SUPERADMIN->value);
            })
            ->lockForUpdate()
            ->get();

        if ($matches->isNotEmpty()) {
            $existing = $matches->first();

            return $matches->count() === 1
                && $existing->role === UserRole::SUPERADMIN
                && strtolower($existing->email) === $email
                && $existing->phone_number === $phone
                && $existing->hotel_id === null
                && $existing->supervisor_id === null
                && $existing->active
                && $existing->email_verified_at !== null
                ? 'existing'
                : 'conflict';
        }

        User::on($connection->getName())->create([
            'name' => $name,
            'email' => $email,
            'phone_number' => $phone,
            'password' => Hash::make($password),
            'role' => UserRole::SUPERADMIN,
            'hotel_id' => null,
            'supervisor_id' => null,
            'active' => true,
            'email_verified_at' => now(),
        ]);

        return 'created';
    }
}
