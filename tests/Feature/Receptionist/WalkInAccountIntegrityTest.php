<?php

use App\Enums\RoomStatus;
use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 1, 10)->startOfDay());
    $this->hotel = Hotel::factory()->create();
    $this->actor = User::factory()->create(['role' => UserRole::RECEPTIONIST, 'hotel_id' => $this->hotel->id]);
    $room = Room::factory()->create(['hotel_id' => $this->hotel->id, 'price' => 100, 'status' => RoomStatus::AVAILABLE]);
    $this->payload = ['guestName' => 'Walk-in Name', 'guestPhone' => '+251911000082',
        'guestEmail' => 'collision@example.test', 'roomNumber' => $room->id,
        'checkIn' => '2026-01-10', 'checkOut' => '2026-01-12', 'paymentMethod' => 'cash'];
    $this->actingAs($this->actor, 'sanctum');
});

it('T18 does not mutate or associate an existing account even when contact fields match', function (UserRole $role) {
    $victim = User::factory()->create([
        'role' => $role,
        'hotel_id' => $role === UserRole::CLIENT ? null : Hotel::factory()->create()->id,
        'email' => $this->payload['guestEmail'],
        'name' => 'Original Account',
        'phone_number' => $this->payload['guestPhone'],
    ]);
    $before = $victim->fresh()->getRawOriginal();
    $this->postJson('/api/receptionist/reservations', $this->payload)->assertCreated();
    $reservation = Reservation::sole();
    expect($victim->fresh()->getRawOriginal())->toBe($before)
        ->and($reservation->user_id)->not->toBe($victim->id)
        ->and(Reservation::where('user_id', $victim->id)->count())->toBe(0)
        ->and($reservation->guest_email)->toBe($this->payload['guestEmail'])
        ->and($reservation->guest_phone)->toBe($this->payload['guestPhone'])
        ->and($reservation->user->active)->toBeFalse()
        ->and($reservation->user->email_verified_at)->toBeNull()
        ->and(Payment::sole()->reservation_id)->toBe($reservation->id);
})->with([UserRole::ADMIN, UserRole::MANAGER, UserRole::SUPERADMIN, UserRole::RECEPTIONIST, UserRole::CLIENT]);

it('T18 creates an isolated unverified guest record without claiming a contact identity', function () {
    $this->postJson('/api/receptionist/reservations', $this->payload)->assertCreated();
    $reservation = Reservation::sole();
    $guest = $reservation->user;
    expect($guest)->not->toBeNull();
    expect($guest->role)->toBe(UserRole::CLIENT)
        ->and($guest->active)->toBeFalse()
        ->and($guest->email_verified_at)->toBeNull()
        ->and($guest->email)->toEndWith('@walkin.local')
        ->and($guest->phone_number)->toBeNull()
        ->and($guest->tokens()->count())->toBe(0)
        ->and($reservation->guest_name)->toBe($this->payload['guestName'])
        ->and($reservation->guest_email)->toBe($this->payload['guestEmail'])
        ->and($reservation->guest_phone)->toBe($this->payload['guestPhone'])
        ->and(Payment::sole()->reservation_id)->toBe($reservation->id);
    $this->assertDatabaseMissing('users', ['email' => $this->payload['guestEmail']]);
    $this->assertDatabaseMissing('users', ['phone_number' => $this->payload['guestPhone']]);
});

it('T18 preserves repeat walk-ins and contact search without automatic account linking', function () {
    $this->postJson('/api/receptionist/reservations', $this->payload)->assertCreated();
    $anotherRoom = Room::factory()->create(['hotel_id' => $this->hotel->id, 'price' => 100, 'status' => RoomStatus::AVAILABLE]);
    $this->postJson('/api/receptionist/reservations', array_replace($this->payload, ['roomNumber' => $anotherRoom->id]))->assertCreated();
    expect(Reservation::distinct()->count('user_id'))->toBe(2)
        ->and(Payment::count())->toBe(2);
    $this->getJson('/api/receptionist/reservations?search='.urlencode($this->payload['guestEmail']))
        ->assertOk()->assertJsonCount(2, 'data');
});

it('S11 excludes raw contact, special requests and arbitrary input from walk-in operational logs', function () {
    $logger = Log::getLogger();
    $handler = new TestHandler;
    $logger->pushHandler($handler);
    $payload = array_replace($this->payload, [
        'guestName' => 'synthetic-sensitive-guest',
        'guestEmail' => 'synthetic-sensitive@example.test',
        'guestPhone' => '+251911000083',
        'specialRequests' => 'synthetic-private-request',
        'password' => 'synthetic-password-secret',
    ]);
    try {
        $this->postJson('/api/receptionist/reservations', array_replace($payload, [
            'paymentMethod' => 'synthetic-invalid-payment-secret',
        ]))->assertUnprocessable();
        $this->postJson('/api/receptionist/reservations', $payload)->assertCreated();

        $records = $handler->getRecords();
        $messages = array_map(fn ($record) => $record->message, $records);
        expect($messages)->toContain('Receptionist walk-in reservation request received',
            'Receptionist walk-in reservation validation failed',
            'Receptionist walk-in reservation created successfully');
        $serialized = json_encode($records, JSON_THROW_ON_ERROR);
        foreach (['guestName', 'guestEmail', 'guestPhone', 'specialRequests', 'password'] as $field) {
            expect($serialized)->not->toContain($payload[$field]);
        }
        expect($serialized)->not->toContain('synthetic-invalid-payment-secret');
    } finally {
        $logger->popHandler();
    }
});

it('DB02-B searches exact reservation IDs and text without crossing hotel scope', function () {
    $this->postJson('/api/receptionist/reservations', $this->payload)->assertCreated();
    $own = Reservation::sole();
    // Search includes guest account email; remove random UUID digits from this fixture.
    $own->user->update(['email' => 'own-guest@walkin.local']);
    $otherHotel = Hotel::factory()->create();
    $otherRoom = Room::factory()->create(['hotel_id' => $otherHotel->id, 'price' => 100, 'status' => RoomStatus::AVAILABLE]);
    $otherActor = User::factory()->create(['role' => UserRole::RECEPTIONIST, 'hotel_id' => $otherHotel->id]);
    $this->actingAs($otherActor, 'sanctum');
    $this->postJson('/api/receptionist/reservations', array_replace($this->payload, ['roomNumber' => $otherRoom->id]))->assertCreated();
    $other = Reservation::whereKeyNot($own->id)->sole();

    $this->actingAs($this->actor, 'sanctum');
    foreach ([(string) $own->id, '000'.$own->id, $this->payload['guestEmail'], 'Walk-in Name'] as $term) {
        $this->getJson('/api/receptionist/reservations?'.http_build_query(['search' => $term]))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $own->id);
    }
    foreach ([(string) $other->id, '9223372036854775808', '123abc', '1e99', 'no-such-guest'] as $term) {
        $this->getJson('/api/receptionist/reservations?'.http_build_query(['search' => $term]))
            ->assertOk()->assertJsonCount(0, 'data');
    }
});
