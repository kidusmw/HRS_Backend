<?php

use App\Enums\UserRole;
use App\Models\Backup;
use App\Models\User;
use App\Services\BackupService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

it('does not report a failed full backup command as a new successful archive', function () {
    $root = sys_get_temp_dir().'/hrs-backup-'.bin2hex(random_bytes(12));
    $previousStorage = storage_path();
    $previousRoot = config('filesystems.disks.local.root');
    File::ensureDirectoryExists($root.'/app/private/Laravel');
    // Deliberately pre-existing artifact. No actual backup command or external storage.
    File::put($root.'/app/private/Laravel/old.zip', 'stale synthetic archive');
    try {
        app()->useStoragePath($root);
        config(['filesystems.disks.local.root' => $root.'/app/private']);
        Storage::forgetDisk('local');
        Artisan::shouldReceive('call')->with('backup:run', Mockery::on(fn (array $options) => isset($options['--filename'])
            && preg_match('/^hrs-[0-9a-f-]{36}\.zip$/', $options['--filename'])
            && $options['--only-to-disk'] === 'local'))->once()->andReturn(1);
        $actor = User::factory()->create(['role' => UserRole::SUPERADMIN]);
        try {
            app(BackupService::class)->runFullBackup($actor);
        } catch (Exception $e) {
            // The service may throw, but must persist a failed status.
        }
        $backup = Backup::sole();
        expect($backup->status)->toBe('failed')->and($backup->path)->toBeNull();
    } finally {
        app()->useStoragePath($previousStorage);
        config(['filesystems.disks.local.root' => $previousRoot]);
        Storage::forgetDisk('local');
        File::deleteDirectory($root);
    }
});
