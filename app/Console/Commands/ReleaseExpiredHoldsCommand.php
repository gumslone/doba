<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Booking\BookingService;
use App\Enums\BookingStatus;
use App\Models\Booking;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class ReleaseExpiredHoldsCommand extends Command
{
    protected $signature = 'holds:release';

    protected $description = 'Cancel pending bookings whose checkout hold has expired and release their inventory';

    /**
     * Runs every minute (§15). The whole release goes through the same
     * BookingService transition as a staff cancellation — decrementing
     * `held` and stamping `released_at` under the same lock — so there is
     * exactly one code path that releases inventory, and it is the one the
     * tests already pin down.
     */
    public function handle(BookingService $bookings): int
    {
        $expired = Booking::query()
            ->where('status', BookingStatus::Pending)
            ->whereHas('holds', static fn ($query) => $query
                ->whereNull('released_at')
                ->where('expires_at', '<=', now()))
            ->get();

        $released = 0;

        foreach ($expired as $candidate) {
            try {
                // Asked again under the row lock. The list above is a
                // moment old: a payment webhook may have confirmed this
                // booking since, and "confirmed → cancelled" is a legal
                // transition — the job used to cancel a stay that had
                // just been paid for, and credit-note its invoice.
                $released += (int) DB::transaction(function () use ($candidate, $bookings): bool {
                    /** @var Booking|null $booking */
                    $booking = Booking::query()->lockForUpdate()->find($candidate->id);

                    if ($booking === null
                        || $booking->status !== BookingStatus::Pending
                        || ! $booking->holds()->whereNull('released_at')->where('expires_at', '<=', now())->exists()) {
                        return false;
                    }

                    $bookings->transition($booking, BookingStatus::Cancelled, BookingService::HOLD_EXPIRED);

                    return true;
                });
            } catch (Throwable $e) {
                // One booking that cannot be released must not keep every
                // other room held for ever.
                report($e);
            }
        }

        if ($released > 0) {
            $this->info("Released {$released} expired holds.");
        }

        return self::SUCCESS;
    }
}
