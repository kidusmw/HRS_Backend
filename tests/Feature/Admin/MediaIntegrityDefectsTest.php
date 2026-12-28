<?php

use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\HotelImage;
use App\Models\Room;
use App\Models\RoomImage;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

it('T16 does not reuse a surviving image path after another image is deleted', function (string $kind) {
    config(['filesystems.media_disk' => 'public']);
    Storage::fake('public');
    $hotel = Hotel::factory()->create();
    $room = Room::factory()->create(['hotel_id' => $hotel->id]);
    $this->actingAs(User::factory()->create(['hotel_id' => $hotel->id, 'role' => UserRole::ADMIN]), 'sanctum');
    $model = $kind === 'room' ? RoomImage::class : HotelImage::class;
    $url = "/api/admin/$kind-images";
    $upload = function () use ($kind, $room, $url) {
        $image = UploadedFile::fake()->createWithContent('image.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jR1sAAAAASUVORK5CYII='));
        $payload = ['images' => [$image]];
        if ($kind === 'room') {
            $payload['room_id'] = $room->id;
        }
        $this->post($url, $payload, ['Accept' => 'application/json'])->assertCreated();
    };
    $upload();
    $upload();
    [$first, $survivor] = $model::orderBy('id')->get()->all();
    $this->deleteJson("$url/{$first->id}")->assertOk();
    $upload();
    $new = $model::orderByDesc('id')->firstOrFail();
    expect($new->id)->not->toBe($survivor->id);
    expect($new->image_url)->not->toBe($survivor->image_url);
    Storage::disk('public')->assertExists($survivor->image_url);
    Storage::disk('public')->assertExists($new->image_url);
})->with(['hotel', 'room']);
