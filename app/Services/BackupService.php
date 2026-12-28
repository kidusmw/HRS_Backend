<?php

namespace App\Services;

use App\Models\Backup;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use ZipArchive;

class BackupService
{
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
            $this->validateArchive($disk, $path, $size);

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
                'hotel' => $hotel->toArray(),
                'rooms' => $hotel->rooms()->get()->map(fn ($room) => $room->toArray()),
                'reservations' => Reservation::whereHas('room', fn ($q) => $q->where('hotel_id', $hotelId))
                    ->with(['room', 'user'])
                    ->get()
                    ->map(fn ($res) => $res->toArray()),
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
        $backup->refresh();
        $backup->status = 'failed';
        $backup->path = null;
        $backup->size_bytes = null;
        $backup->save();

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
     * Inspect ZIP structure and safe member names without extracting anything.
     * A successful structural check is not a database restore rehearsal.
     */
    private function validateArchive(FilesystemAdapter $disk, string $path, int $size): void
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
                $files = 0;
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
                    $seen[$key] = true;
                    $opsys = 0;
                    $attributes = 0;
                    if ($zip->getExternalAttributesIndex($index, $opsys, $attributes)
                        && $opsys === ZipArchive::OPSYS_UNIX
                        && (($attributes >> 16) & 0170000) === 0120000) {
                        throw new RuntimeException('Backup archive contains a symbolic link');
                    }
                    if (! str_ends_with($name, '/')) {
                        $files++;
                    }
                }
                if ($files === 0) {
                    throw new RuntimeException('Backup archive contains no files');
                }
            } finally {
                $zip->close();
            }
        } finally {
            fclose($temporary);
        }
    }
}
