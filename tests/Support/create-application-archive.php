<?php

use App\Enums\UserRole;
use App\Models\User;
use App\Services\BackupService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Storage;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$work = realpath(getenv('HRS_ARCHIVE_WORK') ?: '/nonexistent');
if (getenv('GITHUB_ACTIONS') !== 'true' || getenv('HRS_ARCHIVE_CI') !== '1'
    || ! $app->environment('testing') || config('database.default') !== 'mysql'
    || config('database.connections.mysql.host') !== '127.0.0.1'
    || config('database.connections.mysql.database') !== 'hrs_ci'
    || config('database.connections.mysql.url') || ! $work
    || ! is_file($work.'/fixture/recovery-marker.txt') || env('BACKUP_DISK') !== 'local') {
    throw new RuntimeException('Refusing to run archive outside isolated CI.');
}
$app->useStoragePath($work.'/storage');
config([
    'filesystems.disks.local.root' => storage_path('app/private'),
    'backup.backup.name' => 'Laravel',
    'backup.backup.source.files.include' => [$work.'/fixture'],
    'backup.backup.source.files.exclude' => [],
    'backup.backup.source.files.relative_path' => $work,
    'backup.backup.source.databases' => ['mysql'],
    'backup.backup.destination.disks' => ['local'],
    'backup.backup.temporary_directory' => $work.'/backup-temp',
    'backup.backup.password' => null,
    'backup.notifications.notifications' => [],
    'database.connections.mysql.dump' => ['dump_binary_path' => $work.'/bin', 'use_single_transaction' => true],
]);
Storage::forgetDisk('local');
$actor = User::factory()->create(['role' => UserRole::SUPERADMIN]);
$backup = app(BackupService::class)->runFullBackup($actor);
if ($backup->status !== 'success' || ! $backup->path || ! Storage::disk('local')->exists($backup->path)
    || (int) $backup->size_bytes <= 0 || (int) $backup->size_bytes !== Storage::disk('local')->size($backup->path)) {
    throw new RuntimeException('Application did not return a valid archive.');
}
$actual = Storage::disk('local')->path($backup->path);
if (! copy($actual, $work.'/application.zip')) {
    throw new RuntimeException('Cannot stage application archive for restoration.');
}
echo "Actual BackupService produced a nonempty Spatie archive.\n";
