<?php

use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\HotelSetting;
use App\Models\User;

it('T14 preserves omitted boolean settings during a partial update', function () {
    $hotel = Hotel::factory()->create();
    $admin = User::factory()->create(['hotel_id' => $hotel->id, 'role' => UserRole::ADMIN]);
    HotelSetting::setValue($hotel->id, 'allow_online_booking', true);
    HotelSetting::setValue($hotel->id, 'email_notifications', true);
    $this->actingAs($admin, 'sanctum')->putJson('/api/admin/settings', ['checkInTime' => '14:00'])->assertOk();
    expect(HotelSetting::getValue($hotel->id, 'check_in_time'))->toBe('14:00')
        ->and(HotelSetting::getValue($hotel->id, 'allow_online_booking'))->toBeTrue()
        ->and(HotelSetting::getValue($hotel->id, 'email_notifications'))->toBeTrue();
});
