<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\User;
use App\Services\BackupService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Spatie\DbDumper\Compressors\GzipCompressor;

function cp05Ir01Archive(array $entries, ?string $symlink = null): string
{
    $temp = tempnam(sys_get_temp_dir(), 'hrs-ir01-zip-');
    try {
        $zip = new ZipArchive;
        if ($zip->open($temp, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Cannot create fixture ZIP');
        }
        foreach ($entries as $name => $bytes) {
            $added = str_ends_with($name, '/') ? $zip->addEmptyDir(rtrim($name, '/')) : $zip->addFromString($name, $bytes);
            if ($added === false) {
                throw new RuntimeException('Cannot add fixture ZIP member');
            }
        }
        if ($symlink !== null) {
            $zip->setExternalAttributesName($symlink, ZipArchive::OPSYS_UNIX, 0120777 << 16);
        }
        if ($zip->close() === false) {
            throw new RuntimeException('Cannot close fixture ZIP');
        }

        return file_get_contents($temp);
    } finally {
        unlink($temp);
    }
}

beforeEach(function () {
    config([
        'backup.backup.name' => 'Synthetic',
        'backup.backup.destination.disks' => ['local'],
        'backup.backup.destination.filename_prefix' => '',
        'backup.backup.source.databases' => ['sqlite'],
        'backup.backup.database_dump_filename_base' => 'connection',
        'backup.backup.database_dump_file_timestamp_format' => null,
        'backup.backup.database_dump_file_extension' => '',
        'backup.backup.database_dump_compressor' => null,
    ]);
    Storage::fake('local');
    Storage::disk('local')->put('Synthetic/previous.zip', 'previous retained artifact');
    $this->actor = User::factory()->create(['role' => UserRole::SUPERADMIN]);
    $this->withToken($this->actor->createToken('ir01-backup')->plainTextToken);
});

it('F02 requires exactly the configured nonempty dump members in a structurally safe new archive', function (string $mode, bool $valid) {
    $dump = 'db-dumps/sqlite-sqlite.sql';
    $media = 'storage/app/public/hotel-images/1/photo.png';
    $entries = [$dump => 'synthetic database dump', $media => 'synthetic media'];
    $symlink = null;
    switch ($mode) {
        case 'media-only':
            unset($entries[$dump]);
            break;
        case 'empty-dump':
            $entries[$dump] = '';
            break;
        case 'wrong-namespace':
            $entries = ['other/sqlite-sqlite.sql' => 'synthetic dump'];
            break;
        case 'unexpected-dump':
            $entries['db-dumps/mysql-other.sql'] = 'unexpected dump';
            break;
        case 'wrong-connection':
            $entries = ['db-dumps/sqlite-other.sql' => 'synthetic dump'];
            break;
        case 'file-directory-conflict':
            $entries[$dump.'/child.sql'] = 'ambiguous child';
            break;
        case 'duplicate-normalized':
            $entries[$dump.'/'] = '';
            break;
        case 'absolute':
            $entries['/unsafe.png'] = 'synthetic bytes';
            break;
        case 'backslash':
            $entries['unsafe\\path.png'] = 'synthetic bytes';
            break;
        case 'symlink':
            $symlink = $media;
            break;
        case 'directory-only':
            $entries = ['db-dumps/' => '', 'storage/' => ''];
            break;
        case 'multi-missing':
        case 'multi-valid':
            config(['backup.backup.source.databases' => ['sqlite', 'pgsql']]);
            if ($mode === 'multi-valid') {
                $entries['db-dumps/postgresql-pgsql.sql'] = 'synthetic PostgreSQL dump';
            }
            break;
        case 'gzip-valid':
            config(['backup.backup.database_dump_compressor' => GzipCompressor::class]);
            unset($entries[$dump]);
            $entries[$dump.'.gz'] = gzencode('synthetic compressed dump');
            break;
        case 'gzip-wrong-extension':
            config(['backup.backup.database_dump_compressor' => GzipCompressor::class]);
            break;
    }
    $bytes = cp05Ir01Archive($entries, $symlink);
    $requested = null;
    Artisan::shouldReceive('call')->once()->andReturnUsing(function ($command, $options) use ($bytes, &$requested) {
        expect($command)->toBe('backup:run')->and($options['--only-to-disk'])->toBe('local');
        $requested = 'Synthetic/'.$options['--filename'];
        Storage::disk('local')->put($requested, $bytes);

        return 0;
    });

    try {
        app(BackupService::class)->runFullBackup($this->actor);
    } catch (RuntimeException $e) {
        if ($valid) {
            throw $e;
        }
    }

    $backup = Backup::sole();
    expect($requested)->not->toBeNull()
        ->and(Storage::disk('local')->get('Synthetic/previous.zip'))->toBe('previous retained artifact');
    if ($valid) {
        expect($backup->status)->toBe('success')
            ->and($backup->path)->toBe($requested)
            ->and((int) $backup->size_bytes)->toBe(strlen($bytes))
            ->and(Storage::disk('local')->get($requested))->toBe($bytes);
        $this->assertDatabaseHas('audit_logs', ['action' => 'backup.completed']);
    } else {
        expect($backup->status)->toBe('failed')
            ->and($backup->path)->toBeNull()
            ->and($backup->size_bytes)->toBeNull()
            ->and(Storage::disk('local')->allFiles())->toBe(['Synthetic/previous.zip']);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'backup.completed']);
        $this->getJson('/api/super_admin/backups/'.$backup->id.'/download')->assertNotFound();
    }
})->with([
    ['media-only', false], ['empty-dump', false], ['wrong-namespace', false],
    ['unexpected-dump', false], ['wrong-connection', false], ['file-directory-conflict', false],
    ['duplicate-normalized', false], ['absolute', false], ['backslash', false], ['symlink', false],
    ['directory-only', false], ['valid', true], ['multi-missing', false], ['multi-valid', true],
    ['gzip-valid', true], ['gzip-wrong-extension', false],
]);

it('preserves the original backup failure and compensates its artifact when recording failure also throws', function () {
    Artisan::shouldReceive('call')->once()->andReturnUsing(function ($command, $options) {
        Storage::disk('local')->put('Synthetic/'.$options['--filename'], 'incomplete new artifact');
        throw new RuntimeException('Synthetic primary backup failure');
    });
    Backup::updating(function (Backup $backup) {
        if ($backup->status === 'failed') {
            throw new RuntimeException('Synthetic secondary database failure');
        }
    });

    expect(fn () => app(BackupService::class)->runFullBackup($this->actor))
        ->toThrow(RuntimeException::class, 'Synthetic primary backup failure');
    $backup = Backup::sole();
    expect($backup->status)->toBe('running')
        ->and($backup->path)->toBeNull()
        ->and(Storage::disk('local')->allFiles())->toBe(['Synthetic/previous.zip'])
        ->and(Storage::disk('local')->get('Synthetic/previous.zip'))->toBe('previous retained artifact');
    $this->assertDatabaseMissing('audit_logs', ['action' => 'backup.completed']);
    $this->getJson('/api/super_admin/backups/'.$backup->id.'/download')->assertNotFound();
});
