<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Hotel;
use App\Models\HotelSetting;
use App\Models\User;

beforeEach(function () {
    $this->hotel = Hotel::factory()->create();
    $this->other = Hotel::factory()->create();
    $actor = User::factory()->create(['role' => UserRole::ADMIN, 'hotel_id' => $this->hotel->id]);
    $this->withToken($actor->createToken('cp05-settings')->plainTextToken);
});

it('T14 preserves an omitted boolean independently of the submitted setting', function (string $omitted, string $submitted, string $column) {
    HotelSetting::setValue($this->hotel->id, 'allow_online_booking', true);
    HotelSetting::setValue($this->hotel->id, 'email_notifications', true);
    HotelSetting::setValue($this->other->id, $column, true);
    $this->putJson('/api/admin/settings', [$submitted => false])->assertOk()
        ->assertJsonPath('data.'.$omitted, true)
        ->assertJsonPath('data.'.$submitted, false);
    expect(HotelSetting::getValue($this->hotel->id, $column))->toBeTrue()
        ->and(HotelSetting::getValue($this->other->id, $column))->toBeTrue();
    $audit = AuditLog::where('action', 'Hotel Settings Updated')->sole();
    expect($audit->meta['changes'])->not->toHaveKey($omitted);
})->with([
    'online omitted' => ['allowOnlineBooking', 'emailNotifications', 'allow_online_booking'],
    'email omitted' => ['emailNotifications', 'allowOnlineBooking', 'email_notifications'],
]);

it('T14 does not create omitted default settings while persisting explicit zero', function () {
    $this->putJson('/api/admin/settings', ['cancellationHours' => 0])->assertOk()
        ->assertJsonPath('data.cancellationHours', 0)
        ->assertJsonPath('data.allowOnlineBooking', true)
        ->assertJsonPath('data.emailNotifications', true);
    $this->assertDatabaseCount('hotel_settings', 1);
    expect(HotelSetting::getValue($this->hotel->id, 'cancellation_hours'))->toBe(0);
});

it('T14 persists explicit false values and supports empty partial updates', function () {
    $this->putJson('/api/admin/settings', ['allowOnlineBooking' => false, 'emailNotifications' => false])->assertOk()
        ->assertJsonPath('data.allowOnlineBooking', false)
        ->assertJsonPath('data.emailNotifications', false);
    $before = HotelSetting::orderBy('id')->get()->map->getRawOriginal()->all();
    $this->putJson('/api/admin/settings', [])->assertOk()
        ->assertJsonPath('data.allowOnlineBooking', false)
        ->assertJsonPath('data.emailNotifications', false);
    expect(HotelSetting::orderBy('id')->get()->map->getRawOriginal()->all())->toBe($before);
});
