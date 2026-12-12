<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A stay moved at the desk kept a hold row for every night it had left.
 * The engine reads hold rows to learn which nights a booking occupies, so
 * cancelling such a stay later "freed" those nights again — nights other
 * guests had since booked. New moves delete the rows; this removes the
 * ones already left behind, for every booking that still has a stay.
 */
return new class extends Migration
{
    public function up(): void
    {
        $bookings = DB::table('bookings')
            ->whereIn('status', ['pending', 'confirmed', 'checked_in'])
            ->select('id', 'check_in', 'check_out');

        foreach ($bookings->cursor() as $booking) {
            DB::table('booking_holds')
                ->where('booking_id', $booking->id)
                ->where(static function ($query) use ($booking): void {
                    $query->where('date', '<', substr((string) $booking->check_in, 0, 10))
                        ->orWhere('date', '>=', substr((string) $booking->check_out, 0, 10));
                })
                ->delete();
        }
    }

    public function down(): void
    {
        // Rows that described nothing are not worth bringing back.
    }
};
