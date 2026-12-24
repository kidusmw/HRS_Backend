<?php

use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\HotelSetting;
use App\Models\User;

beforeEach(function () {
    $this->hotel = Hotel::factory()->create();
    $this->foreign = Hotel::factory()->create();
    $this->admin = User::factory()->create(['hotel_id' => $this->hotel->id, 'role' => UserRole::ADMIN]);
    $this->actingAs($this->admin, 'sanctum');
});

it('returns hotel defaults without borrowing another hotels settings', function () {
    HotelSetting::setValue($this->foreign->id, 'check_in_time', '09:00');
    $this->getJson('/api/admin/settings')->assertOk()
        ->assertJsonPath('data.checkInTime', '15:00')->assertJsonPath('data.checkOutTime', '11:00')
        ->assertJsonPath('data.cancellationHours', 24)->assertJsonPath('data.allowOnlineBooking', true);
});

it('persists settings with correct JSON scalar types and local scope', function () {
    HotelSetting::setValue($this->foreign->id, 'check_in_time', '09:00');
    $this->putJson('/api/admin/settings', ['checkInTime' => '14:00', 'checkOutTime' => '10:00',
        'cancellationHours' => 12, 'allowOnlineBooking' => false, 'emailNotifications' => true,
        'hotel_id' => $this->foreign->id])->assertOk()->assertJsonPath('data.checkInTime', '14:00')
        ->assertJsonPath('data.allowOnlineBooking', false)->assertJsonPath('data.cancellationHours', 12);
    expect(HotelSetting::getValue($this->hotel->id, 'allow_online_booking'))->toBeFalse()
        ->and(HotelSetting::getValue($this->hotel->id, 'email_notifications'))->toBeTrue()
        ->and(HotelSetting::getValue($this->foreign->id, 'check_in_time'))->toBe('09:00');
    $this->assertDatabaseHas('audit_logs', ['action' => 'Hotel Settings Updated', 'hotel_id' => $this->hotel->id]);
});

it('rejects invalid time and cancellation values without persistence', function (array $payload, string $field) {
    $this->putJson('/api/admin/settings', $payload)->assertUnprocessable()->assertJsonValidationErrors($field);
    $this->assertDatabaseCount('hotel_settings', 0);
})->with([[['checkInTime' => '25:00'], 'checkInTime'], [['cancellationHours' => -1], 'cancellationHours']]);
