<?php

use App\Enums\UserRole;
use App\Models\Backup;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

it('F03 exports historical guest snapshots without unrestricted current owner account data', function () {
    Storage::fake('local');
    $hotel = Hotel::factory()->create();
    $foreign = Hotel::factory()->create();
    $actor = User::factory()->create(['hotel_id' => $hotel->id, 'role' => UserRole::ADMIN]);
    $supervisor = User::factory()->create(['hotel_id' => $foreign->id, 'role' => UserRole::MANAGER]);
    $owner = User::factory()->create([
        'hotel_id' => $foreign->id, 'role' => UserRole::RECEPTIONIST, 'supervisor_id' => $supervisor->id,
        'name' => 'Foreign Current Account', 'email' => 'foreign-current@example.test',
        'phone_number' => '+251711987654', 'avatar_path' => 'foreign/avatar.png',
    ]);
    $room = Room::factory()->create(['hotel_id' => $hotel->id]);
    $reservation = Reservation::factory()->create([
        'room_id' => $room->id, 'user_id' => $owner->id,
        'guest_name' => 'Historical Guest', 'guest_email' => 'historical@example.test',
        'guest_phone' => '+251711123456', 'total_amount' => '200.00', 'guests' => 2,
    ]);
    $foreignRoom = Room::factory()->create(['hotel_id' => $foreign->id]);
    Reservation::factory()->create(['room_id' => $foreignRoom->id, 'guest_name' => 'Unrelated Foreign Guest']);
    $this->withToken($actor->createToken('ir01-export')->plainTextToken);
    $this->postJson('/api/admin/backups')->assertSuccessful();
    $backup = Backup::sole();
    $download = $this->getJson('/api/admin/backups/'.$backup->id.'/download')
        ->assertOk()->assertDownload(basename($backup->path));
    $bytes = $download->streamedContent();
    expect($bytes)->toBe(Storage::disk('local')->get($backup->path));
    $data = json_decode($bytes, true, 512, JSON_THROW_ON_ERROR);
    expect($data['hotel']['id'])->toBe($hotel->id)
        ->and(array_column($data['rooms'], 'id'))->toBe([$room->id])
        ->and(array_column($data['users'], 'id'))->toBe([$actor->id])
        ->and(array_column($data['reservations'], 'id'))->toBe([$reservation->id]);
    $export = $data['reservations'][0];
    expect($export['guest_name'])->toBe('Historical Guest')
        ->and($export['guest_email'])->toBe('historical@example.test')
        ->and($export['guest_phone'])->toBe('+251711123456')
        ->and($export['room_id'])->toBe($room->id)
        ->and($export['user_id'])->toBe($owner->id)
        ->and($export['room']['id'])->toBe($room->id)
        ->and($export['total_amount'])->toBe('200.00')
        ->and($export['guests'])->toBe(2)
        ->and($export['user'])->toBe(['id' => $owner->id]);
    foreach (['Foreign Current Account', 'foreign-current@example.test', '+251711987654', 'foreign/avatar.png', 'Unrelated Foreign Guest'] as $marker) {
        expect($bytes)->not->toContain($marker);
    }
});
