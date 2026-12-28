<?php

namespace App\Support;

use App\Models\Hotel;
use App\Models\HotelImage;
use App\Models\RoomImage;
use App\Models\SystemSetting;
use App\Models\User;
use Closure;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class Media
{
    /**
     * Disk name used for user-uploaded media assets.
     */
    public static function diskName(): string
    {
        return (string) config('filesystems.media_disk', 'public');
    }

    /**
     * Filesystem disk used for user-uploaded media assets.
     */
    public static function disk(): FilesystemAdapter
    {
        return Storage::disk(self::diskName());
    }

    /**
     * Stage new immutable object keys before the database write. Compensate
     * failed staging or persistence without touching the previously referenced objects.
     */
    public static function persistUploads(array $files, string $directory, Closure $persist): mixed
    {
        $paths = [];
        try {
            foreach ($files as $index => $file) {
                $name = Str::uuid().'.'.($file->extension() ?: 'bin');
                $path = $directory.'/'.$name;
                if (self::disk()->exists($path)) {
                    throw new RuntimeException('Media object key already exists');
                }
                // Track the key before writing, including ambiguous write failures.
                $paths[$index] = $path;
                if ($file->storeAs($directory, $name, self::diskName()) !== $path) {
                    throw new RuntimeException('Media upload could not be stored');
                }
            }

            return DB::transaction(fn () => $persist($paths));
        } catch (Throwable $e) {
            foreach ($paths as $path) {
                self::deleteIfUnreferenced($path);
            }
            throw $e;
        }
    }

    /**
     * Best-effort cleanup only after the owning database change succeeds.
     * Preserve shared legacy keys referenced by other known media owners.
     */
    public static function deleteIfUnreferenced(?string $path): void
    {
        if (! $path) {
            return;
        }
        try {
            if (HotelImage::where('image_url', $path)->exists()
                || RoomImage::where('image_url', $path)->exists()
                || Hotel::where('logo_path', $path)->exists()
                || User::where('avatar_path', $path)->exists()
                || SystemSetting::getValue('system_logo_path') === $path) {
                return;
            }
            self::deleteIfPresent($path);
        } catch (Throwable $e) {
            Log::warning('Media cleanup deferred', ['exception_type' => $e::class]);
        }
    }

    /**
     * Build an absolute URL for a stored media path (or return the URL as-is).
     */
    public static function url(?string $value): ?string
    {
        if (! $value) {
            return null;
        }

        // Already an absolute URL or data URL (legacy values).
        if (
            str_starts_with($value, 'http://') ||
            str_starts_with($value, 'https://') ||
            str_starts_with($value, 'data:')
        ) {
            return $value;
        }

        $generated = self::disk()->url($value);

        // Some disks (e.g. local public) may return a relative path.
        if (str_starts_with($generated, 'http://') || str_starts_with($generated, 'https://')) {
            return $generated;
        }

        $appUrl = rtrim((string) config('app.url'), '/');

        return $appUrl.$generated;
    }

    /**
     * Delete the stored object if a value is present.
     *
     * For cloud drivers, exists() may be slow or unsupported; delete() is safe
     * to call and we intentionally swallow errors for "missing" objects.
     */
    public static function deleteIfPresent(?string $value): void
    {
        if (! $value) {
            return;
        }

        // Do not attempt to delete remote URLs or legacy data URLs.
        if (
            str_starts_with($value, 'http://') ||
            str_starts_with($value, 'https://') ||
            str_starts_with($value, 'data:')
        ) {
            return;
        }

        try {
            if (! self::disk()->delete($value)) {
                Log::warning('Media deletion deferred');
            }
        } catch (Throwable $e) {
            Log::warning('Media deletion deferred', ['exception_type' => $e::class]);
        }
    }
}
