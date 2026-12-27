<?php

use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\HotelImage;
use App\Models\Room;
use App\Models\RoomImage;
use App\Models\User;
use App\Support\Media;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

function hrsSyntheticPng(string $name = 'image.png'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jR1sAAAAASUVORK5CYII='));
}

beforeEach(function () {
    config(['filesystems.media_disk' => 'public']);
    Storage::fake('public');
    $this->hotel = Hotel::factory()->create();
    $this->foreign = Hotel::factory()->create();
    $this->room = Room::factory()->create(['hotel_id' => $this->hotel->id]);
    $this->foreignRoom = Room::factory()->create(['hotel_id' => $this->foreign->id]);
    $this->actingAs(User::factory()->create(['hotel_id' => $this->hotel->id, 'role' => UserRole::ADMIN]), 'sanctum');
});

it('uploads lists updates and deletes local media with its stored file', function (string $kind) {
    $url = "/api/admin/$kind-images";
    $room = $kind === 'room';
    $model = $room ? RoomImage::class : HotelImage::class;
    $payload = ['images' => [hrsSyntheticPng()], 'alt_text' => ['Original']];
    if ($room) {
        $payload['room_id'] = $this->room->id;
    }
    $this->post($url, $payload, ['Accept' => 'application/json'])->assertCreated();
    $image = $model::sole();
    expect($room ? $image->room_id : $image->hotel_id)->toBe($room ? $this->room->id : $this->hotel->id);
    Storage::disk('public')->assertExists($image->image_url);
    $list = $url.($room ? '?room_id='.$this->room->id : '');
    $this->getJson($list)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $image->id);
    $this->putJson("$url/{$image->id}", ['alt_text' => 'Updated', 'is_active' => false])->assertOk()
        ->assertJsonPath('data.altText', 'Updated')->assertJsonPath('data.isActive', false);
    $this->getJson($list.($room ? '&' : '?').'only_active=1')->assertOk()->assertJsonCount(0, 'data');
    $this->deleteJson("$url/{$image->id}")->assertOk();
    expect($model::find($image->id))->toBeNull();
    Storage::disk('public')->assertMissing($image->image_url);
})->with(['hotel', 'room']);

it('protects foreign images and their storage objects from modification', function (string $kind) {
    $room = $kind === 'room';
    $model = $room ? RoomImage::class : HotelImage::class;
    $path = 'synthetic/foreign.png';
    Storage::disk('public')->put($path, 'foreign object');
    $image = $model::create(($room ? ['room_id' => $this->foreignRoom->id] : ['hotel_id' => $this->foreign->id])
        + ['image_url' => $path, 'alt_text' => 'Foreign', 'display_order' => 1, 'is_active' => true]);
    $url = "/api/admin/$kind-images";
    $this->getJson($url.($room ? '?room_id='.$this->room->id : ''))->assertOk()->assertJsonCount(0, 'data');
    $this->putJson("$url/{$image->id}", ['alt_text' => 'Changed'])->assertNotFound();
    $this->deleteJson("$url/{$image->id}")->assertNotFound();
    expect($image->fresh()->alt_text)->toBe('Foreign');
    Storage::disk('public')->assertExists($path);
})->with(['hotel', 'room']);

it('denies foreign room upload and listing', function () {
    $this->getJson('/api/admin/room-images?room_id='.$this->foreignRoom->id)->assertNotFound();
    $this->post('/api/admin/room-images', ['room_id' => $this->foreignRoom->id, 'images' => [hrsSyntheticPng()]], ['Accept' => 'application/json'])->assertNotFound();
    $this->assertDatabaseCount('room_images', 0);
    expect(Storage::disk('public')->allFiles())->toBe([]);
});

it('rejects non-image uploads without creating records or objects', function (string $kind) {
    $payload = ['images' => [UploadedFile::fake()->create('bad.txt', 1, 'text/plain')]];
    if ($kind === 'room') {
        $payload['room_id'] = $this->room->id;
    }
    $this->post("/api/admin/$kind-images", $payload, ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors('images.0');
    expect(Storage::disk('public')->allFiles())->toBe([]);
    $this->assertDatabaseCount($kind.'_images', 0);
})->with(['hotel', 'room']);

it('uploads and reads the local hotel logo without changing another hotel', function () {
    $this->foreign->update(['logo_path' => 'synthetic/foreign-logo.png']);
    $this->getJson('/api/admin/hotel-logo')->assertOk()->assertJsonPath('data.hotelId', $this->hotel->id);
    $this->post('/api/admin/hotel-logo', ['logo' => hrsSyntheticPng('logo.png'), 'hotel_id' => $this->foreign->id], ['Accept' => 'application/json'])->assertCreated();
    $path = $this->hotel->fresh()->logo_path;
    expect($path)->not->toBeNull()->and($this->foreign->fresh()->logo_path)->toBe('synthetic/foreign-logo.png');
    Storage::disk('public')->assertExists($path);
    $this->getJson('/api/admin/hotel-logo')->assertOk()->assertJsonPath('data.hotelId', $this->hotel->id)
        ->assertJsonPath('data.logoUrl', Media::url($path));
});
