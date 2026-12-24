<?php

use App\Enums\PaymentMethod;
use App\Enums\PaymentTransactionStatus;
use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;

it('scopes payment listing searching and detail to the administrator hotel', function () {
    $hotel = Hotel::factory()->create();
    $actor = User::factory()->create(['hotel_id' => $hotel->id, 'role' => UserRole::ADMIN]);
    $own = Reservation::factory()->create(['room_id' => Room::factory()->create(['hotel_id' => $hotel->id])->id]);
    $foreign = Reservation::factory()->create();
    $payment = fn ($reservation, $ref) => Payment::create(['reservation_id' => $reservation->id, 'amount' => 100, 'currency' => 'ETB',
        'method' => PaymentMethod::CHAPA, 'status' => PaymentTransactionStatus::PAID, 'transaction_reference' => $ref]);
    $local = $payment($own, 'local-payment-ref');
    $other = $payment($foreign, 'foreign-payment-ref');
    $this->actingAs($actor, 'sanctum');
    $this->getJson('/api/admin/payments')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $local->id);
    $this->getJson('/api/admin/payments?search=foreign-payment-ref')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/api/admin/payments/{$other->id}")->assertNotFound();
    $this->getJson("/api/admin/payments/{$local->id}")->assertOk()->assertJsonPath('data.id', $local->id);
});
