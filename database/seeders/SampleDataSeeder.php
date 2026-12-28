<?php

namespace Database\Seeders;

use App\Enums\PaymentStatus;
use App\Enums\RoomStatus;
use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;
use App\Support\MinorUnits;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class SampleDataSeeder extends Seeder
{
    private const HOTELS = [
        ['name' => 'Grand Hotel', 'city' => 'Addis Ababa', 'country' => 'Ethiopia', 'phone' => '+251900000101', 'email' => 'grand@stayfinder.example.test'],
        ['name' => 'Plaza Hotel', 'city' => 'Hawassa', 'country' => 'Ethiopia', 'phone' => '+251900000102', 'email' => 'plaza@stayfinder.example.test'],
        ['name' => 'Ocean View Hotel', 'city' => 'Bahir Dar', 'country' => 'Ethiopia', 'phone' => '+251900000103', 'email' => 'ocean@stayfinder.example.test'],
    ];

    private const ACCOUNTS = [
        ['name' => 'Hotel Admin 1', 'email' => 'admin1@stayfinder.example.test', 'phone_number' => '+251900000201', 'role' => UserRole::ADMIN],
        ['name' => 'Hotel Admin 2', 'email' => 'admin2@stayfinder.example.test', 'phone_number' => '+251900000202', 'role' => UserRole::ADMIN],
        ['name' => 'Demo Client', 'email' => 'client1@stayfinder.example.test', 'phone_number' => '+251900000203', 'role' => UserRole::CLIENT],
    ];

    public function run(): void
    {
        DemoSeederGuard::ensureAllowed();

        DB::transaction(function () {
            if ($this->existingDemoIsComplete()) {
                return;
            }

            // Do not merge demo fixtures into existing business data or repair
            // a partial fixture set by guessing which records it owns.
            if (Hotel::exists() || Room::exists() || Reservation::exists() || Payment::exists()
                || User::where('email', '!=', 'superadmin@example.com')->exists()) {
                throw new RuntimeException('Demo fixtures require an empty demo database or a complete existing demo fixture set.');
            }

            $hotels = [];
            foreach (self::HOTELS as $fixture) {
                $hotels[] = Hotel::create($fixture + [
                    'description' => 'StayFinder demonstration hotel.',
                    'timezone' => 'Africa/Addis_Ababa',
                ]);
            }

            $users = [];
            foreach (self::ACCOUNTS as $index => $fixture) {
                $users[] = User::create($fixture + [
                    'hotel_id' => $index < 2 ? $hotels[$index]->id : null,
                    'password' => Hash::make('password'),
                    'active' => true,
                    'email_verified_at' => now(),
                ]);
            }

            foreach ([0, 1] as $index) {
                $hotels[$index]->update(['primary_admin_id' => $users[$index]->id]);
            }

            $firstRoom = null;
            foreach ($hotels as $hotel) {
                for ($i = 1; $i <= 10; $i++) {
                    $room = Room::create([
                        'hotel_id' => $hotel->id,
                        'type' => $i <= 3 ? 'Standard' : ($i <= 7 ? 'Deluxe' : 'Suite'),
                        'price' => $i <= 3 ? '100.00' : ($i <= 7 ? '150.00' : '250.00'),
                        'status' => $i % 3 !== 0 ? RoomStatus::AVAILABLE : RoomStatus::UNAVAILABLE,
                        'capacity' => $i <= 7 ? 2 : 4,
                        'description' => "Demo room {$i} at {$hotel->name}",
                    ]);
                    $firstRoom ??= $room;
                }
            }

            $checkIn = now()->startOfDay()->addDays(7);
            $checkOut = $checkIn->copy()->addDays(3);
            $minorUnits = MinorUnits::parse($firstRoom->price) * 3;

            Reservation::create([
                'room_id' => $firstRoom->id,
                'user_id' => $users[2]->id,
                'check_in' => $checkIn,
                'check_out' => $checkOut,
                'status' => 'confirmed',
                'guests' => 2,
                'total_amount' => sprintf('%d.%02d', intdiv($minorUnits, 100), $minorUnits % 100),
                'payment_status' => PaymentStatus::PENDING,
                'special_requests' => 'Demo reservation: late checkout preferred',
            ]);
        });

        $this->command?->info('Local demo fixture seed completed.');
    }

    private function existingDemoIsComplete(): bool
    {
        $hotels = [];
        foreach (self::HOTELS as $fixture) {
            $hotel = Hotel::where('email', $fixture['email'])->where('phone', $fixture['phone'])->first();
            if (! $hotel || $hotel->rooms()->count() !== 10) {
                return false;
            }
            $hotels[] = $hotel;
        }

        $users = [];
        foreach (self::ACCOUNTS as $index => $fixture) {
            $user = User::where('email', $fixture['email'])->where('phone_number', $fixture['phone_number'])->first();
            $hotelId = $index < 2 ? $hotels[$index]->id : null;
            if (! $user || $user->role !== $fixture['role'] || $user->hotel_id !== $hotelId) {
                return false;
            }
            if ($index < 2 && $hotels[$index]->primary_admin_id !== $user->id) {
                return false;
            }
            $users[] = $user;
        }

        return Reservation::where('user_id', $users[2]->id)
            ->whereHas('room', fn ($query) => $query->where('hotel_id', $hotels[0]->id))
            ->where('special_requests', 'Demo reservation: late checkout preferred')
            ->exists();
    }
}
