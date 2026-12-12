<?php

declare(strict_types=1);

namespace App\Domain\Payments;

use App\Domain\Booking\BookingService;
use App\Domain\Booking\NoAvailabilityException;
use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Models\Booking;
use App\Models\Payment;
use App\Support\Alerts\Alerts;
use App\Support\Money;
use App\Support\Webhooks\Webhooks;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The §8 orchestration. Every rule that keeps money and inventory honest
 * lives here, once, for all gateways:
 *
 *  - the WEBHOOK is the source of truth — the browser redirect never
 *    confirms anything
 *  - handlers are idempotent on the gateway payment id; provider retries
 *    (Stripe retries for days) are free
 *  - confirmation re-acquires inventory via BookingService; when the room
 *    is genuinely gone, the guest is refunded automatically — money taken
 *    with no room is recoverable, an overbooked guest at 11pm is not
 */
class PaymentService
{
    public function __construct(protected BookingService $bookings) {}

    /**
     * Start collecting the deposit for a pending booking. The §6 rule:
     * this is the moment the hold clock matters, so callers create the
     * intent as the guest reaches payment, not when the summary renders.
     */
    public function initiate(PaymentGateway $gateway, Booking $booking): ?Payment
    {
        if ($booking->status !== BookingStatus::Pending) {
            throw new InvalidArgumentException(
                "Booking {$booking->reference} is {$booking->status->value}; only pending bookings take a deposit."
            );
        }

        $amount = $booking->deposit_due;

        if ($amount < 1 && ! $gateway instanceof ManualGateway) {
            // A code worth the whole stay, or a hotel that takes no
            // deposit: there is nothing to charge, and a provider asked
            // for a payment of zero refuses — which used to end the
            // booking in an error page after the room was already held.
            $this->bookings->transition($booking, BookingStatus::Confirmed, 'Nothing to pay at booking');

            return null;
        }

        // Derived from the booking (§8): the same booking re-initiating
        // reuses one idempotency key end to end, so neither our payments
        // table nor the provider can double-charge.
        $idempotencyKey = "doba-{$booking->reference}-deposit";

        $gatewayPayment = $gateway->createPayment($booking, $amount, $idempotencyKey);

        $payment = Payment::query()->updateOrCreate(
            ['idempotency_key' => $idempotencyKey],
            [
                'booking_id' => $booking->id,
                'gateway' => $gateway->name(),
                'gateway_payment_id' => $gatewayPayment->gatewayPaymentId,
                'type' => 'deposit',
                'status' => PaymentStatus::Pending,
                'amount' => $amount,
                'currency' => $booking->currency,
                'payload' => self::payloadFor($gatewayPayment),
            ]
        );

        if ($gatewayPayment->confirmImmediately) {
            $this->bookings->transition($booking, BookingStatus::Confirmed, 'Manual payment on arrival/transfer');
        }

        return $payment;
    }

    /**
     * Start collecting what is still owed on a booking the guest holds.
     *
     * The deposit's counterpart, with different rules because the moment
     * is different: the booking is already confirmed, so no inventory
     * hangs on this payment and failure costs nothing but patience.
     *
     * The idempotency key carries the AMOUNT. Retrying the same balance
     * reuses the key end to end, so neither our table nor the provider
     * can double-charge — but a balance that has changed since (an extra
     * added, a partial payment landed) mints a fresh intent rather than
     * charging yesterday's number.
     */
    public function initiateBalance(PaymentGateway $gateway, Booking $booking): Payment
    {
        if (! in_array($booking->status, [BookingStatus::Confirmed, BookingStatus::CheckedIn], true)) {
            throw new InvalidArgumentException(
                "Booking {$booking->reference} is {$booking->status->value}; only a confirmed or checked-in stay has a balance to collect."
            );
        }

        if ($booking->balance_due <= 0) {
            throw new InvalidArgumentException("Booking {$booking->reference} has nothing left to pay.");
        }

        if ($gateway->name() === 'manual') {
            // Manual means the desk settles it. A pending row that nothing
            // will ever confirm is not a payment, it is a loose end.
            throw new InvalidArgumentException('The manual gateway settles balances at the desk, not online.');
        }

        $amount = $booking->balance_due;
        $idempotencyKey = "doba-{$booking->reference}-balance-{$amount}";

        $gatewayPayment = $gateway->createPayment($booking, $amount, $idempotencyKey);

        return Payment::query()->updateOrCreate(
            ['idempotency_key' => $idempotencyKey],
            [
                'booking_id' => $booking->id,
                'gateway' => $gateway->name(),
                'gateway_payment_id' => $gatewayPayment->gatewayPaymentId,
                'type' => 'balance',
                'status' => PaymentStatus::Pending,
                'amount' => $amount,
                'currency' => $booking->currency,
                'payload' => self::payloadFor($gatewayPayment),
            ]
        );
    }

    /**
     * What is stored with a payment so the pay page can finish it.
     *
     * The provider's response, plus the two things the page actually
     * needs under names that do not depend on the provider: where to send
     * the guest, and Stripe's client secret. The page used to dig for the
     * link inside each provider's own response — and found it for none of
     * them, so the guest was shown an empty card form instead.
     *
     * @return array<string,mixed>
     */
    protected static function payloadFor(GatewayPayment $gatewayPayment): array
    {
        return array_filter([
            'approval_url' => $gatewayPayment->approvalUrl,
            'client_secret' => $gatewayPayment->clientSecret,
        ], static fn ($value): bool => $value !== null && $value !== '') + $gatewayPayment->raw;
    }

    /**
     * The guest is back from the provider's page (§8).
     *
     * For a gateway that only authorises there, this is where the money
     * is taken — and the provider's authenticated answer is handled
     * exactly as a webhook would be. Arriving here proves nothing by
     * itself: no capture, no credit.
     */
    public function completeReturn(Payment $payment): void
    {
        if ($payment->status !== PaymentStatus::Pending) {
            return;
        }

        $gateway = GatewayRegistry::make($payment->gateway);

        if (! $gateway instanceof CapturesOnReturn) {
            return;
        }

        $event = $gateway->captureOnReturn($payment);

        if ($event->type === WebhookEvent::SUCCEEDED) {
            $this->handleSucceeded($gateway, $payment, $event);
        }
    }

    /**
     * The webhook handler behind /webhooks/{gateway}. Signature has
     * already been verified by decodeWebhook, or we would not be here.
     */
    public function handleWebhook(PaymentGateway $gateway, WebhookEvent $event): void
    {
        if ($event->type === WebhookEvent::IGNORED) {
            return;
        }

        $payment = Payment::query()
            ->where('gateway', $gateway->name())
            ->where('gateway_payment_id', $event->gatewayPaymentId)
            ->first();

        if ($payment === null) {
            // A verified event for an object we never created — most likely
            // another system on the same account. Log and acknowledge;
            // erroring would only park it in the provider's retry queue.
            Log::warning('Webhook for unknown payment object.', [
                'gateway' => $gateway->name(),
                'gateway_payment_id' => $event->gatewayPaymentId,
            ]);

            return;
        }

        match ($event->type) {
            WebhookEvent::SUCCEEDED => $this->handleSucceeded($gateway, $payment, $event),
            WebhookEvent::FAILED => $this->handleFailed($payment, $event),
            default => null,
        };
    }

    protected function handleSucceeded(PaymentGateway $gateway, Payment $payment, WebhookEvent $event): void
    {
        // Underpayment guard. The event amount is signature-protected, so
        // this is not an attacker vector, but a genuine short capture (a
        // crypto under-payment resolved as complete, a partial auth) must
        // not confirm a booking as fully paid. Credit is always the row's
        // own amount; a short event is treated as a failure to be retried
        // or handled by staff, never a silent confirmation.
        if ($event->amount !== null && $event->amount < $payment->amount) {
            $this->handleFailed($payment, $event);

            Log::warning('Payment webhook amount below the expected deposit; not confirming.', [
                'payment' => $payment->id,
                'expected' => $payment->amount,
                'received' => $event->amount,
            ]);

            return;
        }

        // Idempotency on the gateway payment id (§8): a redelivered
        // success event finds the row already paid and credits nothing.
        $credited = DB::transaction(function () use ($payment, $event): bool {
            /** @var Payment $locked */
            $locked = Payment::query()->lockForUpdate()->findOrFail($payment->id);

            // Partly refunded is paid: a redelivered success must not put
            // the row back to "paid" and credit the whole amount again.
            if (in_array($locked->status, [PaymentStatus::Paid, PaymentStatus::PartiallyRefunded, PaymentStatus::Refunded], true)) {
                return false;
            }

            $locked->update([
                'status' => PaymentStatus::Paid,
                'paid_at' => now(),
                'payload' => array_merge($locked->payload ?? [], ['webhook' => $event->raw]),
            ]);

            /** @var Booking $booking */
            $booking = Booking::query()->lockForUpdate()->findOrFail($locked->booking_id);

            $booking->forceFill([
                'paid_amount' => $booking->paid_amount + $locked->amount,
                // Never below zero: a cancelled stay owes nothing, and
                // money that still arrives for it is a refund to make,
                // not a negative balance.
                'balance_due' => max(0, $booking->balance_due - $locked->amount),
            ])->save();

            return true;
        });

        $fresh = $payment->fresh() ?? $payment;
        $booking = $fresh->booking()->firstOrFail();

        if ($credited) {
            // Declared in WebhookEndpoint::EVENTS since the webhooks slice,
            // emitted since this one. A channel manager reconciling money
            // needs the event, not a poll.
            app(Webhooks::class)->emit('payment.succeeded', $this->paymentPayload($fresh, $booking));
        } elseif ($fresh->status !== PaymentStatus::Paid) {
            return; // refunded since: a late duplicate has nothing to finish
        }

        // From here on the same whether this is the first delivery or a
        // retry. It used to stop at "already paid" — so a crash between
        // crediting the money and confirming the stay left a paid booking
        // pending for ever, and then released its room as unpaid.
        $this->settleBookingFor($gateway, $fresh, $booking);
    }

    /**
     * Money has arrived; make the booking say so, or give the money back.
     */
    protected function settleBookingFor(PaymentGateway $gateway, Payment $payment, Booking $booking): void
    {
        if ($booking->status === BookingStatus::Pending) {
            try {
                // Re-acquires inventory under lock — never trusts that the
                // hold survived the 3-D Secure round trip (§6, §8).
                $this->bookings->transition($booking, BookingStatus::Confirmed, 'Payment received');
            } catch (NoAvailabilityException) {
                $this->returnLatePayment($gateway, $payment, $booking, cancel: true);
            }

            return;
        }

        if ($booking->status !== BookingStatus::Cancelled || $payment->type === 'balance') {
            return; // confirmed already (an earlier delivery, or staff), or a balance on a live stay
        }

        // Cancelled, and now paid. The usual way here: the bank's 3-D
        // Secure page took longer than the hold, the release job cancelled
        // the booking as unpaid a minute before the money landed. That
        // used to be the end of it — a paid payment on a cancelled
        // booking, no room, no refund, and nobody told.
        if ($booking->confirmed_at === null && $booking->cancellation_reason === BookingService::HOLD_EXPIRED) {
            try {
                $this->bookings->reinstate($booking, 'Payment received after the hold had expired');

                return;
            } catch (NoAvailabilityException) {
                // The room really has gone to somebody else.
            }
        }

        $this->returnLatePayment($gateway, $payment, $booking, cancel: false);
    }

    /**
     * Money taken, room gone: never confirm — that would manufacture the
     * overbooking this architecture exists to prevent. Refund in full,
     * and where the rail cannot refund (crypto), say so to a human.
     */
    protected function returnLatePayment(PaymentGateway $gateway, Payment $payment, Booking $booking, bool $cancel): void
    {
        try {
            $this->refund($gateway, $payment);

            $reason = 'Payment arrived after the room was gone; automatically refunded';

            Log::critical('Late payment refunded — the room was no longer free.', [
                'booking' => $booking->reference,
                'payment' => $payment->id,
            ]);
        } catch (\Throwable $refundError) {
            // The payment stays 'paid' and the booking carries the debt,
            // so the liability is visible until staff settle it.
            $reason = 'Payment arrived after the room was gone; MANUAL REFUND REQUIRED';

            $booking->refresh();
            $booking->forceFill(['refund_due' => max($booking->paid_amount, $payment->amount)])->save();

            Log::critical('Late payment needs a MANUAL refund — gateway could not refund.', [
                'booking' => $booking->reference,
                'payment' => $payment->id,
                'gateway' => $gateway->name(),
                'error' => $refundError->getMessage(),
            ]);

            app(Alerts::class)->send('A payment needs refunding by hand: '.$booking->reference, [
                'A payment of '.Money::format($payment->amount, $payment->currency).' arrived for booking '.$booking->reference.' after its room had been released, and the room is no longer free.',
                'The automatic refund failed: '.$refundError->getMessage(),
                'Refund it from the booking page, or in your payment provider\'s dashboard.',
            ]);
        }

        if ($cancel) {
            $this->bookings->transition($booking->fresh() ?? $booking, BookingStatus::Cancelled, $reason);
        }
    }

    protected function handleFailed(Payment $payment, WebhookEvent $event): void
    {
        if (in_array($payment->status, [PaymentStatus::Paid, PaymentStatus::PartiallyRefunded, PaymentStatus::Refunded], true)) {
            // Out-of-order delivery after a success — success wins, and a
            // late "failed" must not erase the record of a refund either.
            return;
        }

        $payment->update([
            'status' => PaymentStatus::Failed,
            'payload' => array_merge($payment->payload ?? [], ['webhook' => $event->raw]),
        ]);

        // The booking stays pending: the guest may retry with another card
        // inside the hold window, and holds:release cleans up if not.
    }

    /**
     * Record money that arrived some other way than through a gateway's
     * checkout — a gift voucher today — as a captured payment.
     *
     * The same effects a succeeded webhook has, in the same order: the
     * payment row, the booking's paid and due amounts, the webhook to
     * partners, and confirmation of a pending booking once its deposit is
     * covered. The caller holds the row locks; this opens no transaction
     * of its own so that a voucher's balance and the payment it funds
     * commit or roll back together.
     *
     * @param  array<string,mixed>  $payload
     */
    public function recordExternal(Booking $booking, string $gateway, int $amount, string $idempotencyKey, array $payload = [], string $reason = 'Paid with a gift voucher'): Payment
    {
        $payment = Payment::query()->create([
            'booking_id' => $booking->id,
            'gateway' => $gateway,
            'gateway_payment_id' => $idempotencyKey,
            'type' => $booking->paid_amount > 0 || $amount < $booking->balance_due ? 'balance' : 'full',
            'status' => PaymentStatus::Paid,
            'amount' => $amount,
            'currency' => $booking->currency,
            'payload' => $payload,
            'paid_at' => now(),
            'idempotency_key' => $idempotencyKey,
        ]);

        $booking->increment('paid_amount', $amount);
        $booking->decrement('balance_due', $amount);

        $booking = $booking->fresh();

        app(Webhooks::class)->emit('payment.succeeded', $this->paymentPayload($payment, $booking));

        // A hold the voucher has paid the deposit of is a booking.
        if ($booking->status === BookingStatus::Pending && $booking->paid_amount >= $booking->deposit_due) {
            $this->bookings->transition($booking, BookingStatus::Confirmed, $reason);
        }

        return $payment;
    }

    /**
     * Money taken at the desk (§8): cash, the terminal, a transfer that
     * arrived.
     *
     * Until this existed, a stay paid in cash showed its whole price as
     * still owing for ever — on the guest's own booking page too, where
     * it could be paid a second time online.
     *
     * @throws InvalidArgumentException when the amount is not owed
     */
    public function recordAtDesk(Booking $booking, int $amount, string $method, ?string $note = null, ?int $userId = null): Payment
    {
        if (! in_array($method, DeskGateway::METHODS, true)) {
            throw new InvalidArgumentException("Unknown payment method [{$method}].");
        }

        return DB::transaction(function () use ($booking, $amount, $method, $note, $userId): Payment {
            /** @var Booking $locked */
            $locked = Booking::query()->lockForUpdate()->findOrFail($booking->id);

            if ($locked->status === BookingStatus::Cancelled) {
                throw new InvalidArgumentException('A cancelled booking takes no payment.');
            }

            if ($amount < 1 || $amount > $locked->balance_due) {
                throw new InvalidArgumentException('The amount is more than is owed on this booking.');
            }

            return $this->recordExternal(
                $locked,
                'desk',
                $amount,
                'doba-desk-'.$locked->id.'-'.Str::lower(Str::random(12)),
                array_filter(['method' => $method, 'note' => $note, 'user_id' => $userId], static fn ($v) => $v !== null && $v !== ''),
                'Paid at the desk ('.$method.')',
            );
        }, attempts: 3);
    }

    /**
     * What may still be refunded on a payment, in minor units.
     */
    public function refundable(Payment $payment): int
    {
        if (! in_array($payment->status, [PaymentStatus::Paid, PaymentStatus::PartiallyRefunded], true) || $payment->type === 'refund') {
            return 0;
        }

        return max(0, $payment->amount - $this->alreadyRefunded($payment));
    }

    protected function alreadyRefunded(Payment $payment): int
    {
        // Refund rows never carry the provider object id — the webhook
        // idempotency index (gateway, gateway_payment_id) reserves that
        // pair for the original. They link back through the key prefix.
        return (int) Payment::query()
            ->where('type', 'refund')
            ->where('idempotency_key', 'like', "doba-refund-{$payment->id}-%")
            ->sum('amount');
    }

    /**
     * Give back what a cancelled stay is owed, where no bank is involved.
     *
     * A gift voucher is the hotel's own ledger: putting the money back on
     * it moves nothing outside the building, so it happens by itself the
     * moment the guest cancels inside their free window. Card and cash
     * refunds are a person's decision and stay one — the booking carries
     * what is owed until somebody presses the button.
     *
     * @return int what went back onto vouchers, in minor units
     */
    public function settleCancellation(Booking $booking): int
    {
        $restored = 0;

        $payments = $booking->payments()
            ->where('gateway', 'voucher')
            ->whereIn('status', [PaymentStatus::Paid->value, PaymentStatus::PartiallyRefunded->value])
            ->where('type', '!=', 'refund')
            ->orderByDesc('id')
            ->get();

        foreach ($payments as $payment) {
            $owed = (int) $booking->fresh()->refund_due;
            $amount = min($owed, $this->refundable($payment));

            if ($amount < 1) {
                break;
            }

            try {
                $this->refund(GatewayRegistry::make('voucher'), $payment, $amount);
                $restored += $amount;
            } catch (\Throwable $e) {
                Log::error('Could not put a cancelled stay back on its gift voucher.', [
                    'booking' => $booking->reference,
                    'payment' => $payment->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $restored;
    }

    /**
     * A refund, partial or full (§8).
     *
     * Under a lock on the payment row: two clerks pressing Refund at once
     * used to both read "nothing refunded yet" and both reach the
     * provider, leaving twice the money sent and half of it recorded.
     */
    public function refund(PaymentGateway $gateway, Payment $payment, ?int $amount = null): Payment
    {
        $refund = DB::transaction(function () use ($gateway, $payment, $amount): Payment {
            /** @var Payment $payment */
            $payment = Payment::query()->lockForUpdate()->findOrFail($payment->id);

            if ($payment->status !== PaymentStatus::Paid && $payment->status !== PaymentStatus::PartiallyRefunded) {
                throw new InvalidArgumentException('Only captured payments can be refunded.');
            }

            $alreadyRefunded = $this->alreadyRefunded($payment);

            $amount ??= $payment->amount - $alreadyRefunded;

            if ($amount < 1 || $amount + $alreadyRefunded > $payment->amount) {
                throw new InvalidArgumentException('Refund exceeds the refundable remainder.');
            }

            $gateway->refund($payment, $amount);

            $refund = Payment::query()->create([
                'booking_id' => $payment->booking_id,
                'gateway' => $payment->gateway,
                'gateway_payment_id' => null,
                'type' => 'refund',
                'status' => PaymentStatus::Refunded,
                'amount' => $amount,
                'currency' => $payment->currency,
                'refunded_at' => now(),
                'idempotency_key' => "doba-refund-{$payment->id}-".($alreadyRefunded + $amount),
            ]);

            $payment->update([
                'status' => $alreadyRefunded + $amount >= $payment->amount
                    ? PaymentStatus::Refunded
                    : PaymentStatus::PartiallyRefunded,
                'refunded_at' => now(),
            ]);

            /** @var Booking $booking */
            $booking = Booking::query()->lockForUpdate()->findOrFail($payment->booking_id);

            $booking->forceFill([
                'paid_amount' => max(0, $booking->paid_amount - $amount),
                // A cancelled stay owes the hotel nothing: giving the
                // money back must not make it look unpaid.
                'balance_due' => $booking->status === BookingStatus::Cancelled ? 0 : $booking->balance_due + $amount,
                'refund_due' => max(0, $booking->refund_due - $amount),
            ])->save();

            return $refund;
        }, attempts: 1);

        app(Webhooks::class)->emit('payment.refunded', $this->paymentPayload($refund, $refund->booking()->firstOrFail()));

        return $refund;
    }

    /**
     * What a partner is told about money: the booking it belongs to and
     * the amounts — never the gateway's own object, which is theirs to
     * fetch from their own account if they hold one.
     *
     * @return array<string,mixed>
     */
    protected function paymentPayload(Payment $payment, Booking $booking): array
    {
        return [
            'reference' => $booking->reference,
            'type' => $payment->type,
            'amount' => ['amount' => $payment->amount, 'currency' => $payment->currency],
            'paid_total' => ['amount' => $booking->paid_amount, 'currency' => $booking->currency],
            'balance_due' => ['amount' => $booking->balance_due, 'currency' => $booking->currency],
            'updated_at' => $booking->updated_at?->toIso8601String(),
        ];
    }
}
