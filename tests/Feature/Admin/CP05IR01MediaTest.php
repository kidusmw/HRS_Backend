<?php

use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\HotelImage;
use App\Models\Room;
use App\Models\RoomImage;
use App\Models\User;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

function cp05Ir01ImageBytes(string $marker = ''): string
{
    return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jR1sAAAAASUVORK5CYII=').$marker;
}

function cp05Ir01Image(string $marker = ''): UploadedFile
{
    return UploadedFile::fake()->createWithContent('image.png', cp05Ir01ImageBytes($marker));
}

beforeEach(function () {
    config(['filesystems.media_disk' => 'public']);
    Storage::fake('public');
    $this->hotel = Hotel::factory()->create();
    $this->room = Room::factory()->create(['hotel_id' => $this->hotel->id]);
    $this->actor = User::factory()->create(['role' => UserRole::ADMIN, 'hotel_id' => $this->hotel->id]);
    $this->withToken($this->actor->createToken('cp05-ir01-media')->plainTextToken);
});

it('F05 preserves each sparse upload key and its associated metadata and bytes', function (string $kind, array $indices) {
    $payload = ['images' => [], 'alt_text' => [], 'display_order' => [], 'is_active' => []];
    foreach ($indices as $index) {
        $payload['images'][$index] = cp05Ir01Image('image-'.$index);
        $payload['alt_text'][$index] = 'Photograph '.$index;
        $payload['display_order'][$index] = $index + 5;
        $payload['is_active'][$index] = $index !== 2;
    }
    if ($kind === 'room') {
        $payload['room_id'] = $this->room->id;
    }
    $response = $this->post('/api/admin/'.$kind.'-images', $payload, ['Accept' => 'application/json'])->assertCreated();
    $model = $kind === 'hotel' ? HotelImage::class : RoomImage::class;
    expect($model::count())->toBe(count($indices));
    foreach ($indices as $index) {
        $image = $model::where('alt_text', 'Photograph '.$index)->sole();
        expect($image->display_order)->toBe($index + 5)
            ->and($image->is_active)->toBe(match ($image->getConnection()->getDriverName()) {
                'pgsql' => $index !== 2,
                default => (int) ($index !== 2),
            })
            ->and(Storage::disk('public')->get($image->image_url))->toBe(cp05Ir01ImageBytes('image-'.$index));
        $responseImage = collect($response->json('data'))->firstWhere('id', $image->id);
        expect($responseImage['isActive'])->toBe($index !== 2)
            ->and($responseImage['altText'])->toBe('Photograph '.$index)
            ->and($responseImage['displayOrder'])->toBe($index + 5);
    }
    expect(count(Storage::disk('public')->allFiles()))->toBe(count($indices));
})->with([
    'hotel single' => ['hotel', [2]],
    'hotel multiple' => ['hotel', [2, 7]],
    'room single' => ['room', [2]],
    'room multiple' => ['room', [2, 7]],
]);

it('F05 compensates every staged sparse image if the second insert fails', function (string $kind) {
    $model = $kind === 'hotel' ? HotelImage::class : RoomImage::class;
    $payload = ['images' => [2 => cp05Ir01Image('first'), 7 => cp05Ir01Image('second')]];
    if ($kind === 'room') {
        $payload['room_id'] = $this->room->id;
    }
    Storage::disk('public')->put('legacy/keep.png', 'retained');
    $seen = 0;
    $model::creating(function () use (&$seen) {
        if (++$seen === 2) {
            throw new RuntimeException('Synthetic second sparse insert failure');
        }
    });
    $this->post('/api/admin/'.$kind.'-images', $payload, ['Accept' => 'application/json'])->assertServerError();
    expect($seen)->toBe(2)->and($model::count())->toBe(0)
        ->and(Storage::disk('public')->allFiles())->toBe(['legacy/keep.png'])
        ->and(Storage::disk('public')->get('legacy/keep.png'))->toBe('retained');
})->with(['hotel', 'room']);

it('F06 keeps avatar and account state when a replacement storage write fails', function () {
    $path = 'legacy/avatar.png';
    $disk = Storage::disk('public');
    $disk->put($path, 'old avatar');
    $this->actor->update(['avatar_path' => $path]);
    $before = $this->actor->fresh()->getRawOriginal();
    $failing = Mockery::mock(FilesystemAdapter::class);
    $failing->shouldReceive('putFileAs')->once()->andReturn(false);
    $failing->shouldReceive('exists')->andReturnUsing(fn ($key) => $disk->exists($key));
    $failing->shouldReceive('delete')->andReturnUsing(fn ($key) => $disk->delete($key));
    $failing->shouldReceive('url')->andReturnUsing(fn ($key) => $disk->url($key));
    Storage::set('public', $failing);

    $response = $this->put('/api/profile', ['avatar' => cp05Ir01Image(), 'name' => 'Changed name'], ['Accept' => 'application/json']);
    expect($this->actor->fresh()->getRawOriginal())->toBe($before)
        ->and($disk->get($path))->toBe('old avatar')
        ->and($disk->allFiles())->toBe([$path]);
    $response->assertServerError();
});

it('F06 compensates a staged replacement if account persistence throws or is cancelled', function (string $failure) {
    $path = 'legacy/avatar.png';
    Storage::disk('public')->put($path, 'old avatar');
    $this->actor->update(['avatar_path' => $path]);
    $before = $this->actor->fresh()->getRawOriginal();
    $reached = false;
    $staged = null;
    User::updating(function (User $user) use (&$reached, &$staged, $failure) {
        if ($user->id === $this->actor->id && $user->isDirty('avatar_path')) {
            $reached = true;
            $staged = $user->avatar_path;
            if ($failure === 'exception') {
                throw new RuntimeException('Synthetic avatar persistence failure');
            }

            return false;
        }
    });

    $response = $this->put('/api/profile', ['avatar' => cp05Ir01Image(), 'name' => 'Changed name'], ['Accept' => 'application/json']);
    expect($reached)->toBeTrue()->and($staged)->not->toBeNull()
        ->and($staged)->not->toBe($path)
        ->and($this->actor->fresh()->getRawOriginal())->toBe($before)
        ->and(Storage::disk('public')->get($path))->toBe('old avatar')
        ->and(Storage::disk('public')->allFiles())->toBe([$path]);
    $response->assertServerError();
})->with(['exception', 'cancelled']);

it('F06 preserves shared gallery or logo bytes when an avatar is removed or replaced', function (string $owner) {
    $path = 'legacy/shared.png';
    Storage::disk('public')->put($path, 'shared bytes');
    $this->actor->update(['avatar_path' => $path]);
    if ($owner === 'gallery') {
        $image = HotelImage::create(['hotel_id' => $this->hotel->id, 'image_url' => $path, 'display_order' => 1, 'is_active' => true]);
        $this->putJson('/api/profile', ['removeAvatar' => true])->assertOk();
        $this->assertModelExists($image);
        expect($image->fresh()->image_url)->toBe($path)
            ->and($this->actor->fresh()->avatar_path)->toBeNull();
    } else {
        $this->hotel->update(['logo_path' => $path]);
        $this->put('/api/profile', ['avatar' => cp05Ir01Image('replacement')], ['Accept' => 'application/json'])->assertOk();
        expect($this->hotel->fresh()->logo_path)->toBe($path)
            ->and($this->actor->fresh()->avatar_path)->not->toBe($path)
            ->and(Storage::disk('public')->get($this->actor->fresh()->avatar_path))->toBe(cp05Ir01ImageBytes('replacement'));
    }
    expect(Storage::disk('public')->get($path))->toBe('shared bytes');
})->with(['gallery', 'logo']);

it('F06 replaces an exclusive avatar and preserves the exact new bytes', function () {
    $path = 'legacy/avatar.png';
    Storage::disk('public')->put($path, 'old avatar');
    $this->actor->update(['avatar_path' => $path]);
    $this->put('/api/profile', ['avatar' => cp05Ir01Image('exclusive')], ['Accept' => 'application/json'])->assertOk();
    $new = $this->actor->fresh()->avatar_path;
    expect($new)->not->toBe($path)
        ->and(Storage::disk('public')->get($new))->toBe(cp05Ir01ImageBytes('exclusive'))
        ->and(Storage::disk('public')->allFiles())->toBe([$new]);
});
