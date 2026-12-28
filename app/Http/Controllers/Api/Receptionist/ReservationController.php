<?php

namespace App\Http\Controllers\Api\Receptionist;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionStatus;
use App\Enums\RoomStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\BookingInventory;
use App\Support\CurrentWriteAuthority;
use App\Support\MinorUnits;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class ReservationController extends Controller
{
    /**
     * Get all reservations for the receptionist's hotel
     *
     * @return JsonResponse
     */
    public function index(Request $request)
    {
        $receptionist = $request->user();
        $hotelId = $receptionist->hotel_id;

        Log::info('Receptionist reservations list accessed', [
            'receptionist_id' => $receptionist->id,
            'hotel_id' => $hotelId,
        ]);

        if (! $hotelId) {
            Log::warning('Receptionist reservations list accessed without hotel_id', [
                'receptionist_id' => $receptionist->id,
            ]);

            return response()->json([
                'message' => 'User is not associated with a hotel',
            ], 400);
        }

        $perPage = (int) $request->input('per_page', 10);
        $status = $request->input('status');
        $dateFrom = $request->input('date_from') ?? $request->input('start');
        $dateTo = $request->input('date_to') ?? $request->input('end');
        $search = $request->input('search');

        $query = Reservation::query()
            ->with([
                'room',
                'user',
                // Keep provider and reconciliation evidence out of operational responses.
                'payments:id,reservation_id,reservation_intent_id,amount,currency,method,status,transaction_reference,collected_by,paid_at,created_at,updated_at',
            ])
            ->whereHas('room', function ($q) use ($hotelId) {
                $q->where('hotel_id', $hotelId);
            });

        if ($status && $status !== 'all') {
            $query->where('status', $status);
        }

        if ($dateFrom) {
            $query->whereDate('check_in', '>=', Carbon::parse($dateFrom)->toDateString());
        }

        if ($dateTo) {
            $query->whereDate('check_in', '<=', Carbon::parse($dateTo)->toDateString());
        }

        if ($search) {
            // Text search must never be bound to a bigint comparison.
            $reservationId = null;
            if (is_scalar($search) && ctype_digit((string) $search)) {
                $digits = ltrim((string) $search, '0');
                if ($digits !== '' && (strlen($digits) < 19 || (strlen($digits) === 19 && strcmp($digits, '9223372036854775807') <= 0))) {
                    $reservationId = $digits;
                }
            }

            $query->where(function ($q) use ($search, $reservationId) {
                $q->whereHas('user', function ($sub) use ($search) {
                    $sub->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%");
                })->orWhere('guest_name', 'like', "%{$search}%")
                    ->orWhere('guest_email', 'like', "%{$search}%")
                    ->orWhereHas('room', function ($sub) use ($search) {
                        $sub->where('type', 'like', "%{$search}%");
                    });

                if ($reservationId !== null) {
                    $q->orWhere('id', $reservationId);
                }
            });
        }

        $reservations = $query->orderByDesc('created_at')->paginate($perPage);

        // Add amount_paid and currency to each reservation
        $reservations->getCollection()->transform(function ($reservation) {
            $amountPaid = $reservation->capturedMinorUnits($reservation->payments) / 100;

            $currency = Reservation::CURRENCY;

            // Add computed fields to the reservation
            $reservation->amount_paid = $amountPaid;
            $reservation->currency = $currency;

            return $reservation;
        });

        return response()->json($reservations);
    }

    /**
     * Create a walk-in reservation
     *
     * @return JsonResponse
     */
    public function store(Request $request)
    {
        $receptionist = $request->user();
        $hotelId = $receptionist->hotel_id;

        Log::info('Receptionist walk-in reservation creation attempted', [
            'receptionist_id' => $receptionist->id,
            'hotel_id' => $hotelId,
        ]);

        if (! $hotelId) {
            Log::warning('Receptionist walk-in reservation without hotel_id', [
                'receptionist_id' => $receptionist->id,
            ]);

            return response()->json([
                'message' => 'User is not associated with a hotel',
            ], 400);
        }

        Log::info('Receptionist walk-in reservation request received', [
            'receptionist_id' => $receptionist->id,
            'hotel_id' => $hotelId,
        ]);

        $validator = Validator::make($request->all(), [
            'guestName' => 'required|string|max:255',
            'guestEmail' => 'nullable|email|max:255',
            'guestPhone' => 'nullable|string|max:255',
            'roomNumber' => 'required|integer|exists:rooms,id',
            'checkIn' => 'required|date',
            'checkOut' => 'required|date',
            'paymentMethod' => 'required|string|in:cash,transfer',
            'specialRequests' => 'nullable|string|max:1000',
        ]);

        $checkIn = null;
        $checkOut = null;
        $validator->after(function ($validator) use ($request, &$checkIn, &$checkOut) {
            // Preserve the supplied calendar dates, not elapsed hours or UTC
            // conversion of a timestamp. Compare both in the application calendar.
            if (! $validator->errors()->has('checkIn')) {
                $checkIn = Carbon::parse(Carbon::parse($request->input('checkIn'))->toDateString());
                if ($checkIn->lt(Carbon::today())) {
                    $validator->errors()->add('checkIn', 'Check-in must be today or later.');
                }
            }

            if (! $validator->errors()->has('checkOut')) {
                $checkOut = Carbon::parse(Carbon::parse($request->input('checkOut'))->toDateString());
                if ($checkIn !== null && $checkOut->lte($checkIn)) {
                    $validator->errors()->add('checkOut', 'Check-out must be after the check-in calendar date.');
                }
            }
        });

        if ($validator->fails()) {
            Log::warning('Receptionist walk-in reservation validation failed', [
                'receptionist_id' => $receptionist->id,
                'hotel_id' => $hotelId,
                'invalid_fields' => $validator->errors()->keys(),
            ]);

            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        return DB::transaction(function () use ($request, $hotelId, $checkIn, $checkOut) {
            $receptionist = CurrentWriteAuthority::requireCurrent($request, lock: true);

            // Verify room belongs to hotel
            $room = Room::where('id', $request->input('roomNumber'))
                ->where('hotel_id', $hotelId)
                ->first();

            if (! $room) {
                Log::warning('Receptionist attempted walk-in reservation for invalid room', [
                    'receptionist_id' => $receptionist->id,
                    'hotel_id' => $hotelId,
                    'room_id' => $request->input('roomNumber'),
                ]);

                return response()->json([
                    'message' => 'Room not found or does not belong to your hotel',
                ], 404);
            }

            // Check if room is available
            if ($room->status !== RoomStatus::AVAILABLE) {
                Log::warning('Receptionist attempted walk-in reservation for unavailable room', [
                    'receptionist_id' => $receptionist->id,
                    'hotel_id' => $hotelId,
                    'room_id' => $room->id,
                    'room_status' => $room->status?->value,
                ]);

                return response()->json([
                    'message' => 'Room is not available',
                ], 422);
            }

            // Check for date conflicts
            $conflictingReservation = Reservation::where('room_id', $room->id)
                // Inclusive overlap:
                // existing.check_in <= requested.check_out AND existing.check_out >= requested.check_in
                ->whereDate('check_in', '<=', $checkOut->toDateString())
                ->whereDate('check_out', '>=', $checkIn->toDateString())
                ->whereIn('status', ['pending', 'confirmed', 'checked_in'])
                ->exists();

            if ($conflictingReservation) {
                Log::warning('Receptionist walk-in reservation date conflict detected', [
                    'receptionist_id' => $receptionist->id,
                    'hotel_id' => $hotelId,
                    'room_id' => $room->id,
                    'check_in' => $checkIn->toDateString(),
                    'check_out' => $checkOut->toDateString(),
                ]);

                return response()->json([
                    'message' => 'Room is already booked for the selected dates',
                ], 422);
            }

            // Get payment method - try both camelCase and snake_case
            $paymentMethod = $request->input('paymentMethod') ?? $request->input('payment_method');

            if (! $paymentMethod || ! in_array($paymentMethod, ['cash', 'transfer'])) {
                Log::error('Invalid or missing payment method in walk-in reservation', [
                    'receptionist_id' => $receptionist->id,
                    'hotel_id' => $hotelId,
                    'invalid_fields' => ['paymentMethod'],
                ]);

                return response()->json([
                    'message' => 'Payment method is required and must be either cash or transfer',
                ], 422);
            }

            // Whole calendar nights and exact ETB minor units, within decimal(10, 2).
            $nights = (int) $checkIn->diffInDays($checkOut);
            $priceMinor = MinorUnits::parse($room->price);
            if ($priceMinor === null || $priceMinor > intdiv(9999999999, $nights)) {
                return response()->json([
                    'message' => 'Room price or stay total is outside the supported monetary range',
                ], 422);
            }

            $totalMinor = $priceMinor * $nights;
            $totalAmount = sprintf('%d.%02d', intdiv($totalMinor, 100), $totalMinor % 100);

            // A walk-in contact is not proof of control of a customer account.
            // Preserve the existing user relation with an isolated, non-login guest
            // record; the actual contact details belong to the reservation snapshot.
            $guestEmail = $request->input('guestEmail');
            $guestUser = User::create([
                'name' => $request->input('guestName'),
                'email' => 'guest_'.Str::uuid().'@walkin.local',
                'password' => bcrypt(Str::random(32)),
                'role' => UserRole::CLIENT,
                'email_verified_at' => null,
                'active' => false,
                'phone_number' => null,
            ]);

            Log::info('Guest user created for walk-in reservation', [
                'receptionist_id' => $receptionist->id,
                'hotel_id' => $hotelId,
                'guest_user_id' => $guestUser->id,
            ]);

            // Create reservation (walk-in booking)
            $reservation = Reservation::create([
                'room_id' => $room->id,
                'user_id' => $guestUser->id,
                'guest_name' => $request->input('guestName'),
                'guest_email' => $guestEmail,
                'guest_phone' => $request->input('guestPhone'),
                'check_in' => $checkIn,
                'check_out' => $checkOut,
                'status' => 'confirmed', // Walk-ins are automatically confirmed
                'is_walk_in' => true, // Mark as walk-in booking
                'total_amount' => $totalAmount,
                'payment_status' => PaymentStatus::PAID->value,
                'guests' => 1, // Default, can be updated if needed
                'special_requests' => $request->input('specialRequests'),
            ]);

            // Create payment record for walk-in booking (collected/verified by receptionist)
            $methodEnum = match ($paymentMethod) {
                'cash' => PaymentMethod::CASH,
                'transfer' => PaymentMethod::BANK_TRANSFER,
                default => PaymentMethod::CASH,
            };

            $payment = Payment::create([
                'reservation_id' => $reservation->id,
                'amount' => $totalAmount,
                'currency' => 'ETB',
                'method' => $methodEnum->value,
                'status' => PaymentTransactionStatus::PAID->value,
                // DB constraint: transaction_reference is unique (and in some envs effectively NOT NULL).
                // Walk-ins still need a reference for reconciliation, even if not from a gateway.
                'transaction_reference' => 'walkin_'.(string) Str::uuid(),
                'collected_by' => $receptionist->id,
                'meta' => [
                    'walk_in' => true,
                    'nights' => $nights,
                ],
            ]);

            // Update reservation payment_status based on completed payments
            $reservation->calculatePaymentStatus();

            Log::info('Receptionist walk-in payment created', [
                'receptionist_id' => $receptionist->id,
                'hotel_id' => $hotelId,
                'reservation_id' => $reservation->id,
                'payment_id' => $payment->id,
                'method' => $payment->method?->value ?? (string) $payment->method,
                'amount' => (float) $payment->amount,
            ]);

            Log::info('Receptionist walk-in reservation created successfully', [
                'receptionist_id' => $receptionist->id,
                'hotel_id' => $hotelId,
                'reservation_id' => $reservation->id,
                'room_id' => $room->id,
                'guest_user_id' => $guestUser->id,
                'check_in' => $checkIn->toDateString(),
                'check_out' => $checkOut->toDateString(),
            ]);

            // Create audit log for walk-in booking
            AuditLogger::log('reservation.walk_in.created', $receptionist, $hotelId, [
                'reservation_id' => $reservation->id,
                'room_id' => $room->id,
                'guest_user_id' => $guestUser->id,
                'check_in' => $checkIn->toDateString(),
                'check_out' => $checkOut->toDateString(),
                'payment_method' => $paymentMethod,
                'payment_id' => $payment->id,
                'total_amount' => $totalAmount,
                'is_walk_in' => true,
            ]);

            $reservation->load(['room', 'user']);

            return response()->json([
                'message' => 'Walk-in reservation created successfully',
                'data' => $reservation,
            ], 201);
        });
    }

    /**
     * Confirm a pending reservation
     *
     * @return JsonResponse
     */
    public function confirm(Request $request, int $id)
    {
        $receptionist = $request->user();
        $hotelId = $receptionist->hotel_id;

        Log::info('Receptionist reservation confirm attempted', [
            'receptionist_id' => $receptionist->id,
            'hotel_id' => $hotelId,
            'reservation_id' => $id,
        ]);

        if (! $hotelId) {
            return response()->json([
                'message' => 'User is not associated with a hotel',
            ], 400);
        }

        return DB::transaction(function () use ($request, $hotelId, $id) {
            $receptionist = CurrentWriteAuthority::requireCurrent($request, lock: true);

            $reservation = Reservation::with('room', 'user')
                ->whereHas('room', fn ($q) => $q->where('hotel_id', $hotelId))
                ->findOrFail($id);

            $oldStatus = $reservation->status;

            if ($reservation->status !== 'pending') {
                Log::warning('Receptionist attempted to confirm non-pending reservation', [
                    'receptionist_id' => $receptionist->id,
                    'reservation_id' => $id,
                    'current_status' => $reservation->status,
                ]);

                return response()->json([
                    'message' => 'Only pending reservations can be confirmed',
                ], 422);
            }

            $reservation->status = 'confirmed';
            $reservation->save();

            Log::info('Receptionist reservation confirmed successfully', [
                'receptionist_id' => $receptionist->id,
                'hotel_id' => $hotelId,
                'reservation_id' => $id,
                'old_status' => $oldStatus,
                'new_status' => 'confirmed',
                'room_id' => $reservation->room_id,
                'guest_user_id' => $reservation->user_id,
            ]);

            // Create audit log for confirmation
            AuditLogger::log('reservation.confirmed', $receptionist, $hotelId, [
                'reservation_id' => $id,
                'room_id' => $reservation->room_id,
                'old_status' => $oldStatus,
                'new_status' => 'confirmed',
            ]);

            $reservation->load(['room', 'user']);

            return response()->json([
                'message' => 'Reservation confirmed successfully',
                'data' => $reservation,
            ]);
        });
    }

    /**
     * Cancel a reservation
     *
     * @return JsonResponse
     */
    public function cancel(Request $request, int $id)
    {
        $receptionist = $request->user();
        $hotelId = $receptionist->hotel_id;

        Log::info('Receptionist reservation cancel attempted', [
            'receptionist_id' => $receptionist->id,
            'hotel_id' => $hotelId,
            'reservation_id' => $id,
        ]);

        if (! $hotelId) {
            return response()->json([
                'message' => 'User is not associated with a hotel',
            ], 400);
        }

        return DB::transaction(function () use ($request, $hotelId, $id) {
            $receptionist = CurrentWriteAuthority::requireCurrent($request, lock: true);

            $reservation = Reservation::with('room', 'user')
                ->whereHas('room', fn ($q) => $q->where('hotel_id', $hotelId))
                ->findOrFail($id);

            $oldStatus = $reservation->status;

            if (! in_array($reservation->status, ['pending', 'confirmed'])) {
                Log::warning('Receptionist attempted to cancel reservation in invalid status', [
                    'receptionist_id' => $receptionist->id,
                    'reservation_id' => $id,
                    'current_status' => $reservation->status,
                ]);

                return response()->json([
                    'message' => 'Only pending or confirmed reservations can be cancelled',
                ], 422);
            }

            $reservation->status = 'cancelled';
            $reservation->save();

            Log::info('Receptionist reservation cancelled successfully', [
                'receptionist_id' => $receptionist->id,
                'hotel_id' => $hotelId,
                'reservation_id' => $id,
                'old_status' => $oldStatus,
                'new_status' => 'cancelled',
                'room_id' => $reservation->room_id,
                'guest_user_id' => $reservation->user_id,
            ]);

            // Create audit log for cancellation
            AuditLogger::log('reservation.cancelled', $receptionist, $hotelId, [
                'reservation_id' => $id,
                'room_id' => $reservation->room_id,
                'old_status' => $oldStatus,
                'new_status' => 'cancelled',
            ]);

            $reservation->load(['room', 'user']);

            return response()->json([
                'message' => 'Reservation cancelled successfully',
                'data' => $reservation,
            ]);
        });
    }

    /**
     * Check-in a guest
     *
     * @return JsonResponse
     */
    public function checkIn(Request $request, int $id)
    {
        $receptionist = $request->user();
        $hotelId = $receptionist->hotel_id;

        Log::info('Receptionist check-in attempted', [
            'receptionist_id' => $receptionist->id,
            'hotel_id' => $hotelId,
            'reservation_id' => $id,
        ]);

        if (! $hotelId) {
            return response()->json([
                'message' => 'User is not associated with a hotel',
            ], 400);
        }

        return DB::transaction(function () use ($request, $hotelId, $id) {
            $receptionist = CurrentWriteAuthority::requireCurrent($request, lock: true);

            $reservation = Reservation::with('room', 'user')
                ->whereHas('room', fn ($q) => $q->where('hotel_id', $hotelId))
                ->findOrFail($id);

            $oldStatus = $reservation->status;

            if ($reservation->status !== 'confirmed') {
                Log::warning('Receptionist attempted check-in for non-confirmed reservation', [
                    'receptionist_id' => $receptionist->id,
                    'reservation_id' => $id,
                    'current_status' => $reservation->status,
                ]);

                return response()->json([
                    'message' => 'Only confirmed reservations can be checked in',
                ], 422);
            }

            // Check if check-in date is today or in the past
            $checkInDate = Carbon::parse($reservation->check_in);
            if ($checkInDate->isFuture()) {
                Log::warning('Receptionist attempted early check-in', [
                    'receptionist_id' => $receptionist->id,
                    'reservation_id' => $id,
                    'check_in_date' => $checkInDate->toDateString(),
                ]);

                return response()->json([
                    'message' => 'Cannot check in before the check-in date',
                ], 422);
            }

            if (! BookingInventory::canCheckIn($reservation)) {
                return response()->json(['message' => 'Room is not available for check-in'], 422);
            }

            $reservation->status = 'checked_in';
            $reservation->save();

            // Update room status to occupied
            $room = $reservation->room;
            if ($room) {
                $oldRoomStatus = $room->status?->value ?? 'available';
                $room->status = RoomStatus::OCCUPIED;
                $room->save();

                Log::info('Room status updated during check-in', [
                    'receptionist_id' => $receptionist->id,
                    'hotel_id' => $hotelId,
                    'room_id' => $room->id,
                    'old_room_status' => $oldRoomStatus,
                    'new_room_status' => 'occupied',
                ]);
            }

            Log::info('Receptionist check-in completed successfully', [
                'receptionist_id' => $receptionist->id,
                'hotel_id' => $hotelId,
                'reservation_id' => $id,
                'old_status' => $oldStatus,
                'new_status' => 'checked_in',
                'room_id' => $reservation->room_id,
                'guest_user_id' => $reservation->user_id,
            ]);

            // Create audit log for check-in
            AuditLogger::log('reservation.checked_in', $receptionist, $hotelId, [
                'reservation_id' => $id,
                'room_id' => $reservation->room_id,
                'old_status' => $oldStatus,
                'new_status' => 'checked_in',
            ]);

            $reservation->load(['room', 'user']);

            return response()->json([
                'message' => 'Guest checked in successfully',
                'data' => $reservation,
            ]);
        });
    }

    /**
     * Check-out a guest
     *
     * @return JsonResponse
     */
    public function checkOut(Request $request, int $id)
    {
        $receptionist = $request->user();
        $hotelId = $receptionist->hotel_id;

        Log::info('Receptionist check-out attempted', [
            'receptionist_id' => $receptionist->id,
            'hotel_id' => $hotelId,
            'reservation_id' => $id,
        ]);

        if (! $hotelId) {
            return response()->json([
                'message' => 'User is not associated with a hotel',
            ], 400);
        }

        return DB::transaction(function () use ($request, $hotelId, $id) {
            $receptionist = CurrentWriteAuthority::requireCurrent($request, lock: true);

            $reservation = Reservation::with('room', 'user')
                ->whereHas('room', fn ($q) => $q->where('hotel_id', $hotelId))
                ->findOrFail($id);

            $oldStatus = $reservation->status;

            if ($reservation->status !== 'checked_in') {
                Log::warning('Receptionist attempted check-out for non-checked-in reservation', [
                    'receptionist_id' => $receptionist->id,
                    'reservation_id' => $id,
                    'current_status' => $reservation->status,
                ]);

                return response()->json([
                    'message' => 'Only checked-in reservations can be checked out',
                ], 422);
            }

            $reservation->status = 'checked_out';
            $reservation->save();

            // Update room status to maintenance (for cleaning)
            $room = $reservation->room;
            if ($room) {
                $oldRoomStatus = $room->status?->value ?? 'available';

                // Future bookings do not constitute physical occupancy.
                $hasOtherCheckedInGuests = BookingInventory::hasCheckedInGuest($room->id, $reservation->id);

                // Keep occupancy for an actual remaining guest; otherwise require cleaning.
                $room->status = $hasOtherCheckedInGuests
                    ? RoomStatus::OCCUPIED
                    : RoomStatus::MAINTENANCE;
                $room->save();

                Log::info('Room status updated during check-out', [
                    'receptionist_id' => $receptionist->id,
                    'hotel_id' => $hotelId,
                    'room_id' => $room->id,
                    'old_room_status' => $oldRoomStatus,
                    'new_room_status' => $room->status->value,
                    'has_other_checked_in_guests' => $hasOtherCheckedInGuests,
                ]);
            }

            Log::info('Receptionist check-out completed successfully', [
                'receptionist_id' => $receptionist->id,
                'hotel_id' => $hotelId,
                'reservation_id' => $id,
                'old_status' => $oldStatus,
                'new_status' => 'checked_out',
                'room_id' => $reservation->room_id,
                'guest_user_id' => $reservation->user_id,
            ]);

            // Create audit log for check-out
            AuditLogger::log('reservation.checked_out', $receptionist, $hotelId, [
                'reservation_id' => $id,
                'room_id' => $reservation->room_id,
                'old_status' => $oldStatus,
                'new_status' => 'checked_out',
            ]);

            $reservation->load(['room', 'user']);

            return response()->json([
                'message' => 'Guest checked out successfully',
                'data' => $reservation,
            ]);
        });
    }
}
