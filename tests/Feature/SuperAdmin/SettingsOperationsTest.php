<?php

use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\HotelSetting;
use App\Models\SystemSetting;
use App\Models\User;
use App\Support\Media;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    config(['filesystems.media_disk' => 'public']);
    Storage::fake('public');
});

it('exposes only public branding settings', function () {
    SystemSetting::setValue('system_name', 'Synthetic Hotel System');
    SystemSetting::setValue('stripe_enabled', true);
    SystemSetting::setValue('system_logo_path', 'https://example.test/legacy.png');
    $this->getJson('/api/system/settings')->assertOk()->assertExactJson([
        'data' => ['systemName' => 'Synthetic Hotel System', 'systemLogoUrl' => null],
    ]);
});

it('reads and updates system settings while preserving fixed values and omitted settings', function () {
    $actor = User::factory()->create(['role' => UserRole::SUPERADMIN]);
    SystemSetting::setValue('telebirr_enabled', true);
    $this->actingAs($actor, 'sanctum')->getJson('/api/super_admin/settings/system')
        ->assertOk()->assertJsonPath('data.defaultCurrency', 'ETB')->assertJsonPath('data.defaultTimezone', 'UTC');
    $this->putJson('/api/super_admin/settings/system', ['systemName' => 'Updated System', 'stripeEnabled' => true,
        'chapaEnabled' => false, 'defaultCurrency' => 'USD'])->assertOk()
        ->assertJsonPath('data.systemName', 'Updated System')->assertJsonPath('data.stripeEnabled', true)
        ->assertJsonPath('data.telebirrEnabled', true)->assertJsonPath('data.chapaEnabled', true)
        ->assertJsonPath('data.defaultCurrency', 'ETB');
    expect(SystemSetting::getValue('stripe_enabled'))->toBeTrue()
        ->and(SystemSetting::getValue('telebirr_enabled'))->toBeTrue();
    $this->assertDatabaseHas('audit_logs', ['action' => 'System Settings Updated', 'user_id' => $actor->id]);
});

it('uploads a system logo and exposes its stored path through public branding', function () {
    $actor = User::factory()->create(['role' => UserRole::SUPERADMIN]);
    $file = UploadedFile::fake()->createWithContent('logo.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jR1sAAAAASUVORK5CYII='));
    $this->actingAs($actor, 'sanctum')->post('/api/super_admin/settings/system', ['logo' => $file], ['Accept' => 'application/json'])->assertOk();
    $path = SystemSetting::getValue('system_logo_path');
    expect($path)->toMatch('/^system-logos\/[0-9a-f-]{36}\.png$/');
    expect(Storage::disk('public')->get($path))->toBe(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC0lEQVR42mP8/x8AAwMCAO+jR1sAAAAASUVORK5CYII='));
    Storage::disk('public')->assertExists($path);
    $this->getJson('/api/system/settings')->assertOk()->assertJsonPath('data.systemLogoUrl', Media::url($path));
});

it('reads and writes selected hotel timezone without changing another hotel', function () {
    $hotel = Hotel::factory()->create();
    $other = Hotel::factory()->create();
    HotelSetting::setValue($other->id, 'timezone', 'UTC');
    $this->actingAs(User::factory()->create(['role' => UserRole::SUPERADMIN]), 'sanctum');
    $url = "/api/super_admin/settings/hotel/{$hotel->id}";
    $this->putJson($url, ['timezone' => 'Africa/Addis_Ababa'])->assertOk()->assertJsonPath('timezone', 'Africa/Addis_Ababa');
    $this->getJson($url)->assertOk()->assertJsonPath('timezone', 'Africa/Addis_Ababa');
    expect(HotelSetting::getValue($other->id, 'timezone'))->toBe('UTC');
    $this->putJson($url, ['timezone' => 'invalid-zone'])->assertUnprocessable()->assertJsonValidationErrors('timezone');
    $this->getJson('/api/super_admin/settings/hotel/'.($hotel->id + 100000))->assertNotFound();
});

it('denies ordinary customers access to privileged settings', function () {
    $hotel = Hotel::factory()->create();
    $this->actingAs(User::factory()->create(), 'sanctum');
    $this->getJson('/api/super_admin/settings/system')->assertForbidden();
    $this->putJson('/api/super_admin/settings/system', ['systemName' => 'Denied'])->assertForbidden();
    $this->postJson('/api/super_admin/settings/system', ['systemName' => 'Denied'])->assertForbidden();
    $this->getJson("/api/super_admin/settings/hotel/{$hotel->id}")->assertForbidden();
    $this->putJson("/api/super_admin/settings/hotel/{$hotel->id}", ['timezone' => 'UTC'])->assertForbidden();
    $this->assertDatabaseCount('system_settings', 0);
});
