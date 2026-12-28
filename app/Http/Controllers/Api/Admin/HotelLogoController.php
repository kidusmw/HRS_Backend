<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreHotelLogoRequest;
use App\Http\Resources\HotelLogoResource;
use App\Models\Hotel;
use App\Support\CurrentWriteAuthority;
use App\Support\Media;
use RuntimeException;

class HotelLogoController extends Controller
{
    /**
     * Get the current hotel's logo.
     */
    public function show()
    {
        $user = auth()->user();
        $hotelId = $user->hotel_id;

        if (! $hotelId) {
            return response()->json(['message' => 'User is not associated with a hotel'], 400);
        }

        $hotel = Hotel::findOrFail($hotelId);

        return new HotelLogoResource($hotel);
    }

    /**
     * Upload/update the current hotel's logo.
     */
    public function store(StoreHotelLogoRequest $request)
    {
        $user = auth()->user();
        $hotelId = $user->hotel_id;

        if (! $hotelId) {
            return response()->json(['message' => 'User is not associated with a hotel'], 400);
        }

        [$hotel, $oldPath] = Media::persistUploads([$request->file('logo')], "hotel-logos/{$hotelId}", function (array $paths) use ($request, $hotelId) {
            CurrentWriteAuthority::requireCurrent($request, lock: true);
            $hotel = Hotel::query()->lockForUpdate()->findOrFail($hotelId);
            $oldPath = $hotel->logo_path;
            $hotel->logo_path = $paths[0];
            if (! $hotel->save()) {
                throw new RuntimeException('Hotel logo was not persisted');
            }

            return [$hotel, $oldPath];
        });
        Media::deleteIfUnreferenced($oldPath);

        return (new HotelLogoResource($hotel))->response()->setStatusCode(201);
    }
}
