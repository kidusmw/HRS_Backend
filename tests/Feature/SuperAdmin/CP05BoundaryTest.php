<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\Hotel;
use App\Models\User;
use App\Support\Media;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;

function cp05BoundaryArchive(): string
{
    $temporary = tempnam(sys_get_temp_dir(), 'hrs-boundary-');
    try {
        $zip = new ZipArchive;
        $zip->open($temporary, ZipArchive::OVERWRITE);
        $entry = match (config('database.default')) {
            'sqlite' => 'db-dumps/sqlite-sqlite.sql',
            'pgsql' => 'db-dumps/postgresql-pgsql.sql',
            'mysql' => 'db-dumps/mysql-mysql.sql',
            default => throw new RuntimeException('Unsupported test database connection'),
        };
        $zip->addFromString($entry, 'synthetic archive bytes');
        $zip->close();

        return file_get_contents($temporary);
    } finally {
        unlink($temporary);
    }
}

it('T16 rejects an unsuccessful storage write before persistence and compensates earlier staged objects', function () {
    config(['filesystems.media_disk' => 'public']);
    Storage::fake('public');
    Storage::disk('public')->put('synthetic/previous.png', 'previous bytes');
    $first = UploadedFile::fake()->createWithContent('first.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jR1sAAAAASUVORK5CYII='));
    $second = Mockery::mock(UploadedFile::class);
    $second->shouldReceive('extension')->once()->andReturn('png');
    $second->shouldReceive('storeAs')->once()->andReturn(false);
    $persisted = false;

    $persist = function () use (&$persisted) {
        $persisted = true;
    };
    expect(fn () => Media::persistUploads([$first, $second], 'synthetic', $persist))->toThrow(RuntimeException::class, 'Media upload could not be stored');

    expect($persisted)->toBeFalse()
        ->and(Storage::disk('public')->allFiles())->toBe(['synthetic/previous.png'])
        ->and(Storage::disk('public')->get('synthetic/previous.png'))->toBe('previous bytes');
});

it('T13 lists and downloads the exact successful full archive on the configured destination', function () {
    config([
        'backup.backup.name' => 'Synthetic',
        'backup.backup.destination.disks' => ['s3'],
        'backup.backup.destination.filename_prefix' => 'prefix-',
    ]);
    Storage::fake('s3');
    $actor = User::factory()->create(['role' => UserRole::SUPERADMIN]);
    $bytes = cp05BoundaryArchive();
    Artisan::shouldReceive('call')->once()->andReturnUsing(function ($command, $options) use ($bytes) {
        expect($command)->toBe('backup:run')->and($options['--only-to-disk'])->toBe('s3');
        Storage::disk('s3')->put('Synthetic/prefix-'.$options['--filename'], $bytes);

        return 0;
    });

    $this->withToken($actor->createToken('backup-boundary')->plainTextToken);
    $this->postJson('/api/super_admin/backups/full')->assertSuccessful()->assertJsonPath('data.status', 'success');
    $backup = Backup::sole();
    expect($backup->path)->toStartWith('Synthetic/prefix-hrs-')
        ->and(Storage::disk('s3')->get($backup->path))->toBe($bytes)
        ->and((int) $backup->size_bytes)->toBe(strlen($bytes));
    $this->getJson('/api/super_admin/backups')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $backup->id);
    $this->getJson('/api/super_admin/backups/'.$backup->id.'/download')->assertOk()->assertDownload(basename($backup->path));
    $this->assertDatabaseHas('audit_logs', ['action' => 'backup.completed', 'user_id' => $actor->id]);
});

it('T13 never exposes a successful backup when its completion audit fails', function (string $kind) {
    config(['backup.backup.name' => 'Laravel', 'backup.backup.destination.disks' => ['local'], 'backup.backup.destination.filename_prefix' => '']);
    Storage::fake('local');
    Storage::disk('local')->put('old/retained.zip', 'old bytes');
    $actor = User::factory()->create(['role' => UserRole::SUPERADMIN]);
    $hotel = Hotel::factory()->create();
    if ($kind === 'full') {
        Artisan::shouldReceive('call')->once()->andReturnUsing(function ($command, $options) {
            Storage::disk('local')->put('Laravel/'.$options['--filename'], cp05BoundaryArchive());

            return 0;
        });
    }
    $reached = false;
    AuditLog::creating(function (AuditLog $log) use (&$reached) {
        if ($log->action === 'backup.completed') {
            $backup = Backup::sole();
            $reached = $backup->status === 'success' && Storage::disk('local')->exists($backup->path);
            throw new RuntimeException('Synthetic backup completion audit failure');
        }
    });
    $this->withToken($actor->createToken('backup-boundary')->plainTextToken)
        ->postJson($kind === 'full' ? '/api/super_admin/backups/full' : '/api/super_admin/backups/hotel/'.$hotel->id)
        ->assertServerError();

    $backup = Backup::sole();
    expect($reached)->toBeTrue()
        ->and($backup->status)->toBe('failed')
        ->and($backup->path)->toBeNull()
        ->and($backup->size_bytes)->toBeNull()
        ->and(Storage::disk('local')->allFiles())->toBe(['old/retained.zip'])
        ->and(Storage::disk('local')->get('old/retained.zip'))->toBe('old bytes');
    $this->getJson('/api/super_admin/backups/'.$backup->id.'/download')->assertNotFound();
    $this->assertDatabaseMissing('audit_logs', ['action' => 'backup.completed']);
})->with(['full', 'hotel']);
