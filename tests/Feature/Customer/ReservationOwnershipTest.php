<?php

use App\Models\Reservation;
use App\Models\User;

it('returns only reservations owned by the authenticated customer', function () {
    $customer = User::factory()->create();
    $own = Reservation::factory()->create(['user_id' => $customer->id]);
    Reservation::factory()->create();
    $this->actingAs($customer, 'sanctum')->getJson('/api/customer/reservations')
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $own->id);
});

it('does not expose reservations to guests', function () {
    $this->getJson('/api/customer/reservations')->assertUnauthorized();
});
