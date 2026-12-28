<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Hotel;
use App\Models\HotelImage;
use App\Models\Room;
use App\Models\RoomImage;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

function cp05MediaPng(): UploadedFile
{
    return UploadedFile::fake()->createWithContent('image.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jR1sAAAAASUVORK5CYII='));
}

beforeEach(function () {
    config(['filesystems.media_disk' => 'public']);
    Storage::fake('public');
    $this->hotel = Hotel::factory()->create();
    $this->room = Room::factory()->create(['hotel_id' => $this->hotel->id]);
    $this->admin = User::factory()->create(['role' => UserRole::ADMIN, 'hotel_id' => $this->hotel->id]);
});

it('T16 rolls back a multi-image upload and cleans staged objects when second record persistence fails', function (string $kind) {
    $this->withToken($this->admin->createToken('media')->plainTextToken);
    $model = $kind === 'hotel' ? HotelImage::class : RoomImage::class;
    $payload = ['images' => [cp05MediaPng(), cp05MediaPng()]];
    if ($kind === 'room') {
        $payload['room_id'] = $this->room->id;
    }
    $seen = 0;
    $model::creating(function () use (&$seen) {
        if (++$seen === 2) {
            throw new RuntimeException('Synthetic second image insert failure');
        }
    });

    $this->post('/api/admin/'.$kind.'-images', $payload, ['Accept' => 'application/json'])->assertServerError();
    expect($seen)->toBe(2)
        ->and($model::count())->toBe(0)
        ->and(Storage::disk('public')->allFiles())->toBe([]);
})->with(['hotel', 'room']);

it('T16 preserves a referenced legacy object when deleting one of two image records', function (string $kind) {
    $model = $kind === 'hotel' ? HotelImage::class : RoomImage::class;
    $path = 'legacy/shared.png';
    Storage::disk('public')->put($path, 'surviving bytes');
    $attributes = ($kind === 'hotel' ? ['hotel_id' => $this->hotel->id] : ['room_id' => $this->room->id])
        + ['image_url' => $path, 'display_order' => 1, 'is_active' => true];
    $first = $model::create($attributes);
    $second = $model::create($attributes);
    $this->withToken($this->admin->createToken('media')->plainTextToken)
        ->deleteJson('/api/admin/'.$kind.'-images/'.$first->id)->assertOk();
    $this->assertModelMissing($first);
    $this->assertModelExists($second);
    expect(Storage::disk('public')->get($path))->toBe('surviving bytes');
})->with(['hotel', 'room']);

it('T16 preserves stored bytes if deleting the database record fails', function (string $kind) {
    $model = $kind === 'hotel' ? HotelImage::class : RoomImage::class;
    $path = 'legacy/keep.png';
    Storage::disk('public')->put($path, 'original bytes');
    $image = $model::create(($kind === 'hotel' ? ['hotel_id' => $this->hotel->id] : ['room_id' => $this->room->id])
        + ['image_url' => $path, 'display_order' => 1, 'is_active' => true]);
    $reached = false;
    $model::deleting(function () use (&$reached) {
        $reached = true;
        throw new RuntimeException('Synthetic image delete failure');
    });

    $this->withToken($this->admin->createToken('media')->plainTextToken)
        ->deleteJson('/api/admin/'.$kind.'-images/'.$image->id)->assertServerError();
    expect($reached)->toBeTrue();
    $this->assertModelExists($image);
    expect(Storage::disk('public')->get($path))->toBe('original bytes');
})->with(['hotel', 'room']);

it('T17 preserves old logo bytes and reference if replacement persistence fails', function (string $endpoint) {
    $system = $endpoint === 'system';
    $actor = $system ? User::factory()->create(['role' => UserRole::SUPERADMIN]) : $this->admin;
    $path = $system ? 'system-logos/system_logo.png' : 'hotel-logos/'.$this->hotel->id.'/logo_'.$this->hotel->id.'.png';
    Storage::disk('public')->put($path, 'old logo bytes');
    if ($system) {
        SystemSetting::setValue('system_logo_path', $path);
    } else {
        $this->hotel->update(['logo_path' => $path]);
    }
    $reached = false;
    if ($endpoint === 'hotel-logo') {
        Hotel::updating(function () use (&$reached) {
            $reached = true;
            throw new RuntimeException('Synthetic hotel logo persistence failure');
        });
    } else {
        AuditLog::creating(function (AuditLog $audit) use (&$reached, $system) {
            if ($audit->action === ($system ? 'System Settings Updated' : 'Hotel Settings Updated')) {
                $reached = true;
                throw new RuntimeException('Synthetic logo audit failure');
            }
        });
    }

    $this->withToken($actor->createToken('media')->plainTextToken);
    $url = match ($endpoint) {
        'system' => '/api/super_admin/settings/system',
        'hotel-logo' => '/api/admin/hotel-logo',
        'settings' => '/api/admin/settings',
    };
    $response = $endpoint === 'settings'
        ? $this->put($url, ['logo' => cp05MediaPng()], ['Accept' => 'application/json'])
        : $this->post($url, ['logo' => cp05MediaPng()], ['Accept' => 'application/json']);
    $response->assertServerError();
    expect($reached)->toBeTrue()
        ->and($system ? SystemSetting::getValue('system_logo_path') : $this->hotel->fresh()->logo_path)->toBe($path)
        ->and(Storage::disk('public')->get($path))->toBe('old logo bytes')
        ->and(Storage::disk('public')->allFiles())->toBe([$path]);
})->with(['system', 'hotel-logo', 'settings']);
