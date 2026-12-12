<?php

declare(strict_types=1);

namespace App\Domain\Payments;

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Support\Routing\Localization;

/**
 * Where a provider sends the guest back to once they have paid, or given
 * up, on the provider's own page (§8).
 *
 * A page about their booking, in their language, behind their manage
 * token: the confirmation page while the deposit is outstanding, the
 * manage page when they were settling a balance. LiqPay used to be handed
 * the home page and PayPal nothing at all, so a guest who had just paid
 * was dropped somewhere that said nothing about it.
 *
 * The page they return to never decides anything by itself. Money is
 * credited by the provider's signed word — a webhook, or the capture the
 * return triggers — never by somebody arriving at a URL.
 */
final class ReturnUrl
{
    public static function for(Booking $booking): string
    {
        $parameters = ['reference' => $booking->reference, 'token' => $booking->manage_token];

        return Localization::route(
            $booking->status === BookingStatus::Pending ? 'booking.confirmation' : 'booking.manage',
            $parameters,
            $booking->locale,
        );
    }
}
