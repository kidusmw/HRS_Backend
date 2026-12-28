<?php

use App\Enums\UserRole;
use App\Models\Backup;
use App\Models\Hotel;
use App\Models\User;
use App\Services\BackupService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;

function cp05ZipBytes(string $entry): string
{
    $temp = tempnam(sys_get_temp_dir(), 'hrs-zip-');
    try {
        $zip = new ZipArchive;
        $zip->open($temp, ZipArchive::OVERWRITE);
        $zip->addFromString($entry, 'synthetic dump bytes');
        $zip->close();

        return file_get_contents($temp);
    } finally {
        unlink($temp);
    }
}

beforeEach(function () {
    config(['backup.backup.name' => 'Laravel', 'backup.backup.destination.disks' => ['local'], 'backup.backup.destination.filename_prefix' => '']);
    Storage::fake('local');
    $this->actor = User::factory()->create(['role' => UserRole::SUPERADMIN]);
});

it('T13 correlates full backup success with the exact new archive, not an older or malformed object', function (string $mode) {
    $old = cp05ZipBytes('db-dumps/old.sql');
    Storage::disk('local')->put('Laravel/old.zip', $old);
    $requested = null;
    Artisan::shouldReceive('call')->once()->withAnyArgs()->andReturnUsing(function ($command, $options = []) use ($mode, &$requested) {
        expect($command)->toBe('backup:run');
        $requested = $options['--filename'] ?? null;
        if ($requested && $mode !== 'missing') {
            $bytes = match ($mode) {
                'corrupt' => 'not a zip',
                'traversal' => cp05ZipBytes('../outside.sql'),
                default => cp05ZipBytes(match (config('database.default')) {
                    'sqlite' => 'db-dumps/sqlite-sqlite.sql',
                    'pgsql' => 'db-dumps/postgresql-pgsql.sql',
                    'mysql' => 'db-dumps/mysql-mysql.sql',
                    default => throw new RuntimeException('Unsupported test database connection'),
                }),
            };
            Storage::disk('local')->put('Laravel/'.$requested, $bytes);
        }

        return $mode === 'failed' ? 1 : 0;
    });
    try {
        app(BackupService::class)->runFullBackup($this->actor);
    } catch (Exception $e) {
        // The failed operation must still persist a failed record.
    }
    $backup = Backup::sole();
    expect($requested)->not->toBeNull()
        ->and(Storage::disk('local')->get('Laravel/old.zip'))->toBe($old);
    if ($mode === 'valid') {
        expect($backup->status)->toBe('success')
            ->and($backup->path)->toBe('Laravel/'.$requested)
            ->and((int) $backup->size_bytes)->toBe(Storage::disk('local')->size($backup->path));
    } else {
        expect($backup->status)->toBe('failed')->and($backup->path)->toBeNull();
    }
})->with(['valid', 'failed', 'missing', 'corrupt', 'traversal']);

it('T13 creates distinct hotel exports even within the same second', function () {
    $hotel = Hotel::factory()->create();
    $this->travelTo(now()->startOfSecond());
    $service = app(BackupService::class);
    $first = $service->runHotelBackup($hotel->id, $this->actor);
    $original = Storage::disk('local')->get($first->path);
    $hotel->update(['name' => 'Changed export name']);
    $second = $service->runHotelBackup($hotel->id, $this->actor);
    expect($first->path)->not->toBe($second->path)
        ->and(Storage::disk('local')->get($first->path))->toBe($original)
        ->and(json_decode(Storage::disk('local')->get($second->path), true)['hotel']['name'])->toBe('Changed export name');
});
