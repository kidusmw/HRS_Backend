<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Requests\SuperAdmin\UpdateHotelSettingsRequest;
use App\Http\Requests\SuperAdmin\UpdateSystemSettingsRequest;
use App\Http\Resources\SystemSettingsResource;
use App\Models\Hotel;
use App\Models\HotelSetting;
use App\Models\SystemSetting;
use App\Services\AuditLogger;
use App\Support\CurrentWriteAuthority;
use App\Support\Media;
use RuntimeException;

class SettingsController extends Controller
{
    public function getSystem()
    {
        // Get the system logo path (stored as file path, not URL)
        $logoPath = SystemSetting::getValue('system_logo_path');
        $resolvedLogoUrl = null;
        if ($logoPath) {
            // Validate that it's a file path, not a data URL or external URL
            // If it's a data URL or external URL, ignore it (old invalid data)
            if (str_starts_with($logoPath, 'data:image/') === false && str_starts_with($logoPath, 'http://') === false && str_starts_with($logoPath, 'https://') === false) {
                // Always treat as storage path and generate URL
                $resolvedLogoUrl = Media::url($logoPath);
            }
        }

        $settings = [
            'systemName' => SystemSetting::getValue('system_name', config('app.name')),
            'systemLogoUrl' => $resolvedLogoUrl,
            'defaultCurrency' => 'ETB', // Always ETB
            'defaultTimezone' => 'UTC', // Always UTC
            // Payment options
            // Chapa is always enabled for customers (no toggle)
            'chapaEnabled' => true,
            'stripeEnabled' => (bool) SystemSetting::getValue('stripe_enabled', false),
            'telebirrEnabled' => (bool) SystemSetting::getValue('telebirr_enabled', false),
        ];

        return new SystemSettingsResource($settings);
    }

    public function updateSystem(UpdateSystemSettingsRequest $request)
    {
        $files = $request->hasFile('logo') ? [$request->file('logo')] : [];
        $oldPath = Media::persistUploads($files, 'system-logos', function (array $paths) use ($request) {
            CurrentWriteAuthority::requireCurrent($request, lock: true);
            // Get current settings before update
            $oldLogoPath = SystemSetting::getValue('system_logo_path');
            // Only generate URL if it's a valid file path (not a data URL or external URL)
            $oldLogoUrl = null;
            if ($oldLogoPath && str_starts_with($oldLogoPath, 'data:image/') === false && str_starts_with($oldLogoPath, 'http://') === false && str_starts_with($oldLogoPath, 'https://') === false) {
                $oldLogoUrl = Media::url($oldLogoPath);
            }

            $oldSettings = [
                'systemName' => SystemSetting::getValue('system_name', config('app.name')),
                'systemLogoUrl' => $oldLogoUrl,
                'defaultCurrency' => 'ETB',
                'defaultTimezone' => 'UTC',
                // Chapa is always enabled for customers (no toggle)
                'chapaEnabled' => true,
                'stripeEnabled' => (bool) SystemSetting::getValue('stripe_enabled', false),
                'telebirrEnabled' => (bool) SystemSetting::getValue('telebirr_enabled', false),
            ];

            $validated = $request->validated();

            // Convert string booleans from FormData to actual booleans
            $validated = array_map(function ($value) {
                if (is_string($value) && ($value === 'true' || $value === 'false')) {
                    return $value === 'true';
                }

                return $value;
            }, $validated);

            $changes = [];

            if ($paths !== []) {
                $path = $paths[0];
                $changes['systemLogoUrl'] = [
                    'old' => $oldLogoUrl,
                    'new' => Media::url($path),
                ];
                SystemSetting::setValue('system_logo_path', $path);
                if (SystemSetting::getValue('system_logo_path') !== $path) {
                    throw new RuntimeException('System logo was not persisted');
                }
                SystemSetting::where('key', 'system_logo_url')->delete();
            }

            // Process other settings (excluding currency and timezone which are fixed)
            foreach ($validated as $key => $value) {
                // Skip currency/timezone (fixed values)
                if ($key === 'defaultCurrency' || $key === 'defaultTimezone') {
                    continue;
                }
                // Chapa is always enabled; ignore updates to chapaEnabled
                if ($key === 'chapaEnabled') {
                    continue;
                }

                $settingKey = match ($key) {
                    'systemName' => 'system_name',
                    'stripeEnabled' => 'stripe_enabled',
                    'telebirrEnabled' => 'telebirr_enabled',
                    default => null,
                };

                if ($settingKey) {
                    $oldValue = $oldSettings[$key] ?? null;
                    if ($oldValue !== $value) {
                        $changes[$key] = [
                            'old' => $oldValue,
                            'new' => $value,
                        ];
                        SystemSetting::setValue($settingKey, $value);
                    }
                }
            }

            // Log the settings update if there were any changes
            if ($changes !== []) {
                AuditLogger::log('System Settings Updated', auth()->user(), null, [
                    'changes' => $changes,
                ]);
            }

            return $paths !== [] ? $oldLogoPath : null;
        });
        Media::deleteIfUnreferenced($oldPath);

        return $this->getSystem();
    }

    public function getHotel(int $hotelId)
    {
        Hotel::findOrFail($hotelId); // Ensure hotel exists

        return response()->json([
            'timezone' => HotelSetting::getValue($hotelId, 'timezone'),
            'logoUrl' => HotelSetting::getValue($hotelId, 'logo_url'),
        ]);
    }

    public function updateHotel(UpdateHotelSettingsRequest $request, int $hotelId)
    {
        Hotel::findOrFail($hotelId); // Ensure hotel exists

        $validated = $request->validated();

        foreach ($validated as $key => $value) {
            HotelSetting::setValue($hotelId, $key, $value);
        }

        return $this->getHotel($hotelId);
    }
}
