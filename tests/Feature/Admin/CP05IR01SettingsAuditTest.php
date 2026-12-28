<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Hotel;
use App\Models\HotelSetting;
use App\Models\User;

beforeEach(function () {
    $this->hotel = Hotel::factory()->create();
    $this->actor = User::factory()->create(['role' => UserRole::ADMIN, 'hotel_id' => $this->hotel->id]);
    $this->withToken($this->actor->createToken('settings-audit')->plainTextToken);
});

it('F07 audits changes from effective defaults with typed old and new values', function () {
    $this->putJson('/api/admin/settings', ['allowOnlineBooking' => false, 'cancellationHours' => 0])
        ->assertOk()->assertJsonPath('data.allowOnlineBooking', false)->assertJsonPath('data.cancellationHours', 0);

    expect(HotelSetting::getValue($this->hotel->id, 'allow_online_booking'))->toBeFalse()
        ->and(HotelSetting::getValue($this->hotel->id, 'cancellation_hours'))->toBe(0);
    $audit = AuditLog::where('action', 'Hotel Settings Updated')->sole();
    expect($audit->hotel_id)->toBe($this->hotel->id)
        ->and($audit->user_id)->toBe($this->actor->id)
        ->and($audit->meta['changes'])->toEqual([
            'allowOnlineBooking' => ['old' => true, 'new' => false],
            'cancellationHours' => ['old' => 24, 'new' => 0],
        ]);
    expect($audit->meta['changes']['allowOnlineBooking'])->toBe(['old' => true, 'new' => false])
        ->and($audit->meta['changes']['cancellationHours'])->toBe(['old' => 24, 'new' => 0]);
});

it('F07 audits first email notification disablement', function () {
    $this->putJson('/api/admin/settings', ['emailNotifications' => false])
        ->assertOk()->assertJsonPath('data.emailNotifications', false);

    $audit = AuditLog::where('action', 'Hotel Settings Updated')->sole();
    expect($audit->meta['changes'])->toBe(['emailNotifications' => ['old' => true, 'new' => false]]);
});

it('F07 does not report an effective change when explicit default values are submitted', function () {
    $this->putJson('/api/admin/settings', ['allowOnlineBooking' => true, 'cancellationHours' => 24])->assertOk();
    $this->assertDatabaseMissing('audit_logs', ['action' => 'Hotel Settings Updated']);
    $this->assertDatabaseCount('hotel_settings', 2);
});

it('F07 preserves settings and audit history on empty or unchanged partial requests', function () {
    HotelSetting::setValue($this->hotel->id, 'allow_online_booking', false);
    HotelSetting::setValue($this->hotel->id, 'cancellation_hours', 0);
    $before = HotelSetting::orderBy('id')->get()->map->getRawOriginal()->all();
    $this->putJson('/api/admin/settings', [])->assertOk();
    $this->putJson('/api/admin/settings', ['allowOnlineBooking' => false, 'cancellationHours' => 0])->assertOk();
    expect(HotelSetting::orderBy('id')->get()->map->getRawOriginal()->all())->toBe($before);
    $this->assertDatabaseMissing('audit_logs', ['action' => 'Hotel Settings Updated']);
});
