<?php

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionStatus;
use App\Enums\RoomStatus;
use App\Models\Hotel;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (getenv('GITHUB_ACTIONS') !== 'true' || getenv('HRS_RESTORE_CI') !== '1'
    || ! $app->environment('testing') || config('database.default') !== 'mysql'
    || config('database.connections.mysql.host') !== '127.0.0.1'
    || config('database.connections.mysql.database') !== 'hrs_ci'
    || config('database.connections.mysql.url')) {
    throw new RuntimeException('Refusing to migrate outside isolated restore CI.');
}
if (Artisan::call('migrate', ['--force' => true]) !== 0) {
    throw new RuntimeException(Artisan::output());
}
$hotel = Hotel::factory()->create(['name' => 'Synthetic Restore Hotel']);
$room = Room::factory()->create(['hotel_id' => $hotel->id, 'status' => RoomStatus::AVAILABLE, 'price' => 100]);
$user = User::factory()->create(['email' => 'restore@example.test']);
$reservation = Reservation::factory()->create(['room_id' => $room->id, 'user_id' => $user->id,
    'status' => 'confirmed', 'check_in' => '2026-01-10', 'check_out' => '2026-01-12',
    'total_amount' => 200, 'payment_status' => PaymentStatus::PAID]);
Payment::create(['reservation_id' => $reservation->id, 'amount' => 200, 'currency' => 'ETB',
    'method' => PaymentMethod::CHAPA, 'status' => PaymentTransactionStatus::PAID,
    'transaction_reference' => 'restore-fixture', 'paid_at' => now()]);
echo "Synthetic linked fixture committed.\n";
