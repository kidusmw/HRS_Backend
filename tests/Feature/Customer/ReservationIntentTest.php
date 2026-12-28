<?php

use App\Actions\Payments\Chapa\CreateReservationIntentAction;
use App\DTO\Payments\Chapa\CreateReservationIntentDto;
use App\Enums\RoomStatus;
use App\Models\Hotel;
use App\Models\Payment;
use App\Models\ReservationIntent;
use App\Models\Room;
use App\Models\User;
use App\Services\Chapa\ChapaClient;
use Illuminate\Database\Eloquent\ModelNotFoundException;

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 1, 10)->startOfDay());
    $this->hotel = Hotel::factory()->create();
    $this->user = User::factory()->create(['phone_number' => '+251911000041']);
    $this->payload = ['hotel_id' => $this->hotel->id, 'room_type' => 'Standard', 'check_in' => '2026-01-10', 'check_out' => '2026-01-13', 'guests' => 1];
});

it('calculates intent price using number of nights and persists ownership', function () {
    Room::factory()->create(['hotel_id' => $this->hotel->id, 'type' => 'Standard', 'price' => 125.50, 'status' => RoomStatus::AVAILABLE]);
    $intent = app(CreateReservationIntentAction::class)->execute(new CreateReservationIntentDto($this->hotel->id, 'Standard', '2026-01-10', '2026-01-13', 1), $this->user->id);
    expect($intent->fresh()->total_amount)->toBe('376.50')
        ->and($intent->nights)->toBe(3)
        ->and($intent->user_id)->toBe($this->user->id)
        ->and($intent->hotel_id)->toBe($this->hotel->id)
        ->and($intent->status)->toBe('pending')
        ->and(Payment::count())->toBe(0);
});

it('rejects invalid intent before contacting payment gateway', function (array $changes, string $field) {
    $this->mock(ChapaClient::class, fn ($mock) => $mock->shouldNotReceive('initiatePayment'));
    $this->actingAs($this->user, 'sanctum')->postJson('/api/customer/reservation-intents', array_replace($this->payload, $changes))
        ->assertUnprocessable()->assertJsonValidationErrors([$field]);
    expect(ReservationIntent::count())->toBe(0)->and(Payment::count())->toBe(0);
})->with([[['guests' => 0], 'guests'], [['check_in' => '2026-01-09'], 'check_in'], [['check_out' => '2026-01-10'], 'check_out']]);

it('requires a phone number before creating a reservation intent', function () {
    $this->user->update(['phone_number' => null]);
    $this->mock(ChapaClient::class, fn ($mock) => $mock->shouldNotReceive('initiatePayment'));
    $this->actingAs($this->user, 'sanctum')->postJson('/api/customer/reservation-intents', $this->payload)
        ->assertUnprocessable()->assertJsonValidationErrors(['phoneNumber']);
    expect(ReservationIntent::count())->toBe(0);
});

it('CP07 S09 preserves hotel existence validation without creating intent or payment', function () {
    $missingHotel = Hotel::max('id') + 1;
    expect(fn () => app(CreateReservationIntentAction::class)->execute(
        new CreateReservationIntentDto($missingHotel, 'Standard', '2026-01-10', '2026-01-13', 1),
        $this->user->id,
    ))->toThrow(ModelNotFoundException::class);
    expect(ReservationIntent::count())->toBe(0)
        ->and(Payment::count())->toBe(0);
});
