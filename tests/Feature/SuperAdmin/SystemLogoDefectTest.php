<?php

use App\Enums\UserRole;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

it('T17 preserves the stored system logo when replacing it with the same extension', function () {
    config(['filesystems.media_disk' => 'public']);
    Storage::fake('public');
    $actor = User::factory()->create(['role' => UserRole::SUPERADMIN]);
    $path = 'system-logos/system_logo.png';
    Storage::disk('public')->put($path, 'old synthetic bytes');
    SystemSetting::setValue('system_logo_path', $path);
    $file = UploadedFile::fake()->createWithContent('logo.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jR1sAAAAASUVORK5CYII='));
    $this->actingAs($actor, 'sanctum')->post('/api/super_admin/settings/system', ['logo' => $file], ['Accept' => 'application/json'])->assertOk();
    $current = SystemSetting::getValue('system_logo_path');
    expect($current)->not->toBeNull();
    Storage::disk('public')->assertExists($current);
    expect(Storage::disk('public')->get($current))->toBe(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jR1sAAAAASUVORK5CYII='));
});
