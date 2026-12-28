<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateHotelSettingsRequest;
use App\Models\Hotel;
use App\Models\HotelSetting;
use App\Services\AuditLogger;
use App\Support\CurrentWriteAuthority;
use App\Support\Media;
use Illuminate\Http\JsonResponse;
use RuntimeException;

class SettingsController extends Controller
{
    /**
     * Get hotel settings for the admin's hotel
     *
     * @return JsonResponse
     *
     * Returns all hotel-specific settings.
     * Returns default values if settings are not configured.
     */
    public function get()
    {
        // get the user and hotel id from the authenticated user
        $user = auth()->user();
        $hotelId = $user->hotel_id;
        $hotel = Hotel::findOrFail($hotelId);

        if (! $hotelId) {
            return response()->json([
                'message' => 'User is not associated with a hotel',
            ], 400);
        }

        $logoPath = $hotel?->logo_path;
        $resolvedLogoUrl = null;
        if ($logoPath) {
            //
            $resolvedLogoUrl = str_starts_with($logoPath, 'http')
                ? $logoPath
                : Media::url($logoPath);
        }

        // Get all settings with defaults
        $settings = [
            'logoUrl' => $resolvedLogoUrl,
            'checkInTime' => HotelSetting::getValue($hotelId, 'check_in_time', '15:00'),
            'checkOutTime' => HotelSetting::getValue($hotelId, 'check_out_time', '11:00'),
            'cancellationHours' => (int) HotelSetting::getValue($hotelId, 'cancellation_hours', 24),
            'allowOnlineBooking' => (bool) HotelSetting::getValue($hotelId, 'allow_online_booking', true),
            'emailNotifications' => (bool) HotelSetting::getValue($hotelId, 'email_notifications', true),
        ];

        return response()->json(['data' => $settings]);
    }

    /**
     * Update hotel settings for the admin's hotel
     *
     * @return JsonResponse
     *
     * Updates hotel-specific settings.
     * Logs changes via AuditLogger.
     */
    public function update(UpdateHotelSettingsRequest $request)
    {
        $user = auth()->user();
        $hotelId = $user->hotel_id;

        if (! $hotelId) {
            return response()->json([
                'message' => 'User is not associated with a hotel',
            ], 400);
        }

        $files = $request->hasFile('logo') ? [$request->file('logo')] : [];
        $oldPath = Media::persistUploads($files, "hotel-logos/{$hotelId}", function (array $paths) use ($request, $hotelId) {
            $user = CurrentWriteAuthority::requireCurrent($request, lock: true);
            $hotel = Hotel::query()->lockForUpdate()->findOrFail($hotelId);
            $changes = [];

            $validated = $request->validated();

            // Omitted settings are not writes. Explicit false and zero are valid.
            $settingsToSave = [
                'check_in_time' => $validated['checkInTime'] ?? null,
                'check_out_time' => $validated['checkOutTime'] ?? null,
                'cancellation_hours' => array_key_exists('cancellationHours', $validated) ? (int) $validated['cancellationHours'] : null,
                'allow_online_booking' => array_key_exists('allowOnlineBooking', $validated) ? $request->boolean('allowOnlineBooking') : null,
                'email_notifications' => array_key_exists('emailNotifications', $validated) ? $request->boolean('emailNotifications') : null,
            ];

            // Save each setting (direct upsert to ensure persistence)
            foreach ($settingsToSave as $settingKey => $value) {
                if ($value === null) {
                    continue;
                }

                $oldValue = HotelSetting::getValue($hotelId, $settingKey);

                // Use the model helper to ensure JSON columns receive valid JSON text
                // (MySQL JSON rejects raw strings like 15:00 unless encoded as "15:00")
                HotelSetting::setValue($hotelId, $settingKey, $value);

                // Track changes for audit log (loose comparison for type differences)
                if ($oldValue != $value) {
                    $camelKey = lcfirst(str_replace('_', '', ucwords($settingKey, '_')));
                    $changes[$camelKey] = [
                        'old' => $oldValue,
                        'new' => $value,
                    ];
                }
            }

            $oldPath = null;
            if ($paths !== []) {
                $path = $paths[0];
                $oldPath = $hotel->logo_path;
                $changes['logoUrl'] = [
                    'old' => Media::url($oldPath),
                    'new' => Media::url($path),
                ];
                $hotel->logo_path = $path;
                if (! $hotel->save()) {
                    throw new RuntimeException('Hotel logo was not persisted');
                }
            }

            // Log the settings update if there were any changes
            if (! empty($changes)) {
                AuditLogger::log('Hotel Settings Updated', $user, $hotelId, [
                    'changes' => $changes,
                ]);
            }

            return $oldPath;
        });
        Media::deleteIfUnreferenced($oldPath);

        return $this->get();
    }
}
