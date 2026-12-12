<?php

declare(strict_types=1);

namespace App\Domain\Payments;

use App\Models\Payment;

/**
 * A gateway whose payments are only AUTHORISED on its page and must be
 * captured by us when the guest comes back (PayPal's order flow).
 *
 * Without the capture nothing is ever charged and no "payment completed"
 * event is ever sent: the guest approved, returned, and the booking
 * expired as unpaid.
 */
interface CapturesOnReturn
{
    /**
     * Capture the approved payment and report the outcome in the same
     * shape a webhook would. IGNORED when there is nothing to capture
     * (not approved yet, or already captured).
     */
    public function captureOnReturn(Payment $payment): WebhookEvent;
}
