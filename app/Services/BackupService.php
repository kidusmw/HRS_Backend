<?php

namespace App\Services;

use App\Models\Backup;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Database\ConfigurationUrlParser;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Spatie\DbDumper\Compressors\GzipCompressor;
use Throwable;
use ZipArchive;

class BackupService
{
    private const ROOM_EXPORT_FIELDS = [
        'id', 'hotel_id', 'type', 'price', 'status', 'capacity', 'description', 'created_at', 'updated_at',
    ];

    public static function fullDiskName(): string
    {
        return (string) config('backup.backup.destination.disks.0', 'local');
    }

    /**
     * Correlate the command to one new archive, never a "latest" file.
     */
    public function runFullBackup(User $user): Backup
    {
        $backup = Backup::create([
            'type' => 'full',
            'status' => 'running',
            'created_by' => $user->id,
        ]);
        $disk = null;
        $ownedPath = null;

        try {
            $expectedDumps = $this->expectedDumpMembers();
            $this->prepareLocalMediaSources();
            $diskName = self::fullDiskName();
            $disk = Storage::disk($diskName);
            $filename = 'hrs-'.Str::uuid().'.zip';
            $path = config('backup.backup.name').'/'.config('backup.backup.destination.filename_prefix', '').$filename;
            if ($disk->exists($path)) {
                throw new RuntimeException('Backup object key already exists');
            }
            $ownedPath = $path;

            $exit = Artisan::call('backup:run', [
                '--filename' => $filename,
                '--only-to-disk' => $diskName,
            ]);
            if ($exit !== 0 || ! $disk->exists($path)) {
                throw new RuntimeException('Backup command failed or its new archive is missing');
            }

            $size = $disk->size($path);
            $this->validateArchive($disk, $path, $size, $expectedDumps);

            return $this->complete($backup, $path, $size, $user);
        } catch (Throwable $e) {
            $this->fail($backup, $disk, $ownedPath);
            throw $e;
        }
    }

    /**
     * Generate a hotel-scoped JSON export on the private local disk.
     */
    public function runHotelBackup(int $hotelId, User $user): Backup
    {
        $hotel = Hotel::findOrFail($hotelId);
        $backup = Backup::create([
            'type' => 'hotel',
            'hotel_id' => $hotelId,
            'status' => 'running',
            'created_by' => $user->id,
        ]);
        $disk = null;
        $ownedPath = null;

        try {
            $data = [
                'hotel' => $hotel->only([
                    'id', 'name', 'city', 'country', 'phone', 'email', 'description',
                    'timezone', 'logo_path', 'primary_admin_id', 'created_at', 'updated_at',
                ]),
                'rooms' => $hotel->rooms()->get()->map(fn ($room) => $room->only(self::ROOM_EXPORT_FIELDS)),
                'reservations' => Reservation::whereHas('room', fn ($q) => $q->where('hotel_id', $hotelId))
                    ->with(['room', 'user:id'])
                    ->get()
                    ->map(fn ($res) => $res->only([
                        'id', 'room_id', 'user_id', 'guest_name', 'guest_email', 'guest_phone',
                        'check_in', 'check_out', 'status', 'is_walk_in', 'total_amount',
                        'payment_status', 'guests', 'special_requests', 'created_at', 'updated_at',
                    ]) + [
                        'room' => $res->room?->only(self::ROOM_EXPORT_FIELDS),
                        'user' => $res->user?->only(['id']),
                    ]),
                'users' => $hotel->users()->get()->map(fn ($user) => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->role->value,
                    'active' => $user->active,
                    'created_at' => $user->created_at?->toIso8601String(),
                ]),
                'exported_at' => now()->toIso8601String(),
            ];

            $disk = Storage::disk('local');
            $path = "hotel-exports/hotel-{$hotelId}-".Str::uuid().'.json';
            if ($disk->exists($path)) {
                throw new RuntimeException('Export object key already exists');
            }
            $ownedPath = $path;
            $bytes = json_encode($data, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
            if (! $disk->put($path, $bytes) || ! $disk->exists($path) || $disk->size($path) !== strlen($bytes)) {
                throw new RuntimeException('Hotel export was not stored completely');
            }

            return $this->complete($backup, $path, strlen($bytes), $user);
        } catch (Throwable $e) {
            $this->fail($backup, $disk, $ownedPath);
            throw $e;
        }
    }

    private function complete(Backup $backup, string $path, int $size, User $user): Backup
    {
        return DB::transaction(function () use ($backup, $path, $size, $user) {
            $backup->status = 'success';
            $backup->path = $path;
            $backup->size_bytes = $size;
            if (! $backup->save()) {
                throw new RuntimeException('Backup record was not persisted');
            }

            AuditLogger::logBackupCompleted($backup->type, $path, $backup->hotel_id, $user);

            return $backup;
        });
    }

    private function fail(Backup $backup, ?FilesystemAdapter $disk, ?string $ownedPath): void
    {
        // Refresh after a possible rollback of success metadata and audit.
        try {
            $backup->refresh();
            $backup->status = 'failed';
            $backup->path = null;
            $backup->size_bytes = null;
            if (! $backup->save()) {
                throw new RuntimeException('Failed backup state was not persisted');
            }
        } catch (Throwable $e) {
            // Preserve the original operation failure and still compensate its owned artifact.
            Log::warning('Backup failure state persistence deferred', ['backup_id' => $backup->id, 'exception_type' => $e::class]);
        }

        if ($disk && $ownedPath) {
            try {
                if (! $disk->delete($ownedPath)) {
                    Log::warning('Backup cleanup deferred', ['backup_id' => $backup->id]);
                }
            } catch (Throwable $e) {
                Log::warning('Backup cleanup deferred', ['backup_id' => $backup->id, 'exception_type' => $e::class]);
            }
        }
    }

    /**
     * V1 uses the locked Spatie naming scheme with connection names, no timestamp,
     * and SQL dumps (optionally gzip). Resolve configuration only, never connect.
     */
    private function expectedDumpMembers(): array
    {
        $base = config('backup.backup.database_dump_filename_base');
        $extension = config('backup.backup.database_dump_file_extension');
        $compressor = config('backup.backup.database_dump_compressor');
        if ($base !== 'connection' || config('backup.backup.database_dump_file_timestamp_format') !== null
            || ! in_array($extension, ['', 'sql'], true)
            || ! in_array($compressor, [null, GzipCompressor::class], true)) {
            throw new RuntimeException('Unsupported full backup dump naming configuration');
        }

        $connections = config('backup.backup.source.databases', []);
        if (! is_array($connections) || $connections === []) {
            throw new RuntimeException('Full backup requires configured database sources');
        }

        $expected = [];
        foreach ($connections as $connection) {
            if (! is_string($connection) || ! preg_match('/\A[A-Za-z0-9_-]+\z/', $connection)) {
                throw new RuntimeException('Invalid backup database connection identity');
            }
            $configuration = config('database.connections.'.$connection);
            if (! is_array($configuration)) {
                throw new RuntimeException('Unknown backup database connection');
            }
            $configuration = (new ConfigurationUrlParser)->parseConfiguration($configuration);
            $driver = match ($configuration['driver'] ?? null) {
                'sqlite' => 'sqlite',
                'mysql' => 'mysql',
                'mariadb' => 'mariadb',
                'pgsql' => 'postgresql',
                default => throw new RuntimeException('Unsupported full backup database driver'),
            };
            $name = 'db-dumps/'.$driver.'-'.$connection.'.sql'.($compressor === GzipCompressor::class ? '.gz' : '');
            if (isset($expected[$name])) {
                throw new RuntimeException('Duplicate backup database source');
            }
            $expected[$name] = true;
        }

        return $expected;
    }

    /**
     * The default roots contain uploaded images, not the application tree.
     * Initialize missing roots and fail closed on unexpected entries/symlinks.
     * Explicitly configured recovery fixtures (e.g. isolated CI) are separate.
     */
    private function prepareLocalMediaSources(): void
    {
        $root = config('filesystems.disks.public.root');
        foreach (config('backup.backup.source.files.include', []) as $directory) {
            if (dirname($directory) !== $root || ! in_array(basename($directory), [
                'avatars', 'hotel-images', 'room-images', 'hotel-logos', 'system-logos',
            ], true)) {
                continue;
            }
            if (is_link($directory)) {
                throw new RuntimeException('Unsafe local media backup source');
            }
            File::ensureDirectoryExists($directory);
            $realRoot = realpath($directory);
            if ($realRoot === false || ! str_starts_with($realRoot, realpath($root).DIRECTORY_SEPARATOR)) {
                throw new RuntimeException('Unsafe local media backup source');
            }
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($iterator as $entry) {
                if ($entry->isLink() || str_starts_with($entry->getFilename(), '.')
                    || (! $entry->isDir() && (! $entry->isFile() || ! in_array(strtolower($entry->getExtension()), [
                        'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'svg', 'avif',
                    ], true)))) {
                    throw new RuntimeException('Unexpected entry in local media backup source');
                }
            }
        }
    }

    /**
     * Inspect ZIP structure and safe member names without extracting anything.
     * A successful structural check is not a database restore rehearsal.
     */
    private function validateArchive(FilesystemAdapter $disk, string $path, int $size, array $expectedDumps): void
    {
        if ($size <= 0) {
            throw new RuntimeException('Backup archive is empty');
        }
        $temporary = tmpfile();
        if (! is_resource($temporary)) {
            throw new RuntimeException('Cannot stage backup validation');
        }

        try {
            $source = $disk->readStream($path);
            if (! is_resource($source)) {
                throw new RuntimeException('Cannot read backup archive');
            }
            try {
                $copied = stream_copy_to_stream($source, $temporary);
            } finally {
                fclose($source);
            }
            if ($copied !== $size || ! fflush($temporary)) {
                throw new RuntimeException('Backup archive size changed or could not be read');
            }

            $zip = new ZipArchive;
            if ($zip->open(stream_get_meta_data($temporary)['uri'], ZipArchive::CHECKCONS | ZipArchive::RDONLY) !== true) {
                throw new RuntimeException('Backup archive is invalid');
            }
            try {
                $seen = [];
                $foundDumps = [];
                for ($index = 0; $index < $zip->numFiles; $index++) {
                    $name = $zip->getNameIndex($index);
                    if (! is_string($name) || $name === '' || str_starts_with($name, '/')
                        || str_contains($name, '\\') || preg_match('/[\x00-\x1f\x7f:]/', $name)) {
                        throw new RuntimeException('Unsafe backup archive entry');
                    }
                    $key = rtrim($name, '/');
                    $segments = explode('/', $key);
                    if ($key === '' || array_intersect($segments, ['', '.', '..']) || isset($seen[$key])) {
                        throw new RuntimeException('Unsafe or duplicate backup archive entry');
                    }
                    $directory = str_ends_with($name, '/');
                    $seen[$key] = $directory;
                    $opsys = 0;
                    $attributes = 0;
                    if ($zip->getExternalAttributesIndex($index, $opsys, $attributes)
                        && $opsys === ZipArchive::OPSYS_UNIX
                        && (($attributes >> 16) & 0170000) === 0120000) {
                        throw new RuntimeException('Backup archive contains a symbolic link');
                    }
                    if (! $directory && str_starts_with($key, 'db-dumps/')) {
                        $member = $zip->statIndex($index);
                        if (! isset($expectedDumps[$key]) || $member === false || $member['size'] <= 0) {
                            throw new RuntimeException('Unexpected or empty database dump member');
                        }
                        $foundDumps[$key] = true;
                    }
                }
                foreach ($seen as $key => $directory) {
                    $parent = dirname($key);
                    while ($parent !== '.') {
                        if (isset($seen[$parent]) && ! $seen[$parent]) {
                            throw new RuntimeException('Conflicting backup archive file and directory');
                        }
                        $parent = dirname($parent);
                    }
                }
                if (array_diff_key($expectedDumps, $foundDumps) !== []) {
                    throw new RuntimeException('Required database dump member missing');
                }
            } finally {
                $zip->close();
            }
        } finally {
            fclose($temporary);
        }
    }
}
