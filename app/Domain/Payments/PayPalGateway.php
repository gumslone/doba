<?php

declare(strict_types=1);

namespace App\Domain\Payments;

use App\Models\Booking;
use App\Models\Payment;
use App\Support\Money;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * PayPal Orders v2 over plain HTTP. Two impedance mismatches handled at
 * this edge and nowhere else:
 *
 *  - PayPal speaks decimal strings ("125.00"); the whole system speaks
 *    integer minor units (§5). Conversion happens here only.
 *  - Webhook authenticity cannot be checked locally: PayPal's scheme
 *    requires calling verify-webhook-signature. That call IS the
 *    verification — skipping it accepts anonymous booking confirmations.
 */
class PayPalGateway implements CapturesOnReturn, PaymentGateway
{
    public function name(): string
    {
        return 'paypal';
    }

    public function createPayment(Booking $booking, int $amount, string $idempotencyKey): GatewayPayment
    {
        $response = $this->client()
            ->withHeaders(['PayPal-Request-Id' => $idempotencyKey])
            ->post($this->base().'/v2/checkout/orders', [
                'intent' => 'CAPTURE',
                'purchase_units' => [[
                    'reference_id' => $booking->reference,
                    'custom_id' => $booking->reference,
                    'amount' => [
                        'currency_code' => $booking->currency,
                        'value' => self::toDecimal($amount, $booking->currency),
                    ],
                ]],
                // Where PayPal sends the guest once they have approved (or
                // backed out). Without it there is no way back, and the
                // approved order is never captured.
                'application_context' => [
                    'return_url' => ReturnUrl::for($booking),
                    'cancel_url' => ReturnUrl::for($booking),
                    'user_action' => 'PAY_NOW',
                    'shipping_preference' => 'NO_SHIPPING',
                ],
            ])
            ->throw()
            ->json();

        $approval = null;

        foreach ((array) ($response['links'] ?? []) as $link) {
            if (is_array($link) && ($link['rel'] ?? null) === 'approve') {
                $approval = $link['href'] ?? null;

                break;
            }
        }

        return new GatewayPayment(
            gatewayPaymentId: (string) $response['id'],
            approvalUrl: $approval,
            raw: $response,
        );
    }

    public function decodeWebhook(Request $request): WebhookEvent
    {
        $event = $request->json()->all();

        $this->verifyWithPayPal($request, $event);

        $resource = $event['resource'] ?? [];

        return match ($event['event_type'] ?? '') {
            'PAYMENT.CAPTURE.COMPLETED' => new WebhookEvent(
                WebhookEvent::SUCCEEDED,
                // supplementary_data carries the order id the payment row
                // was keyed on at creation; the capture id differs from it.
                gatewayPaymentId: (string) ($resource['supplementary_data']['related_ids']['order_id'] ?? $resource['id'] ?? ''),
                amount: self::toMinor($resource['amount']['value'] ?? '0'),
                currency: (string) ($resource['amount']['currency_code'] ?? ''),
                raw: $event,
            ),
            'PAYMENT.CAPTURE.DENIED', 'PAYMENT.CAPTURE.DECLINED' => new WebhookEvent(
                WebhookEvent::FAILED,
                gatewayPaymentId: (string) ($resource['supplementary_data']['related_ids']['order_id'] ?? $resource['id'] ?? ''),
                raw: $event,
            ),
            default => WebhookEvent::ignored(),
        };
    }

    /**
     * Take the money for an order the guest has approved.
     *
     * An order with intent CAPTURE is only an approval until this call:
     * PayPal charges nothing and sends no PAYMENT.CAPTURE.COMPLETED until
     * the merchant captures. The response is PayPal's own authenticated
     * answer, so it is as good as the webhook that follows — which then
     * finds the payment already recorded and does nothing.
     */
    public function captureOnReturn(Payment $payment): WebhookEvent
    {
        $response = $this->client()
            ->withHeaders(['PayPal-Request-Id' => 'capture-'.$payment->idempotency_key])
            ->withBody('{}', 'application/json')
            ->post($this->base()."/v2/checkout/orders/{$payment->gateway_payment_id}/capture");

        if ($response->failed()) {
            // Not approved yet (the guest pressed "cancel and return"), or
            // captured already by an earlier visit: neither is an error.
            return WebhookEvent::ignored();
        }

        $capture = $response->json('purchase_units.0.payments.captures.0');

        if (! is_array($capture) || ($capture['status'] ?? null) !== 'COMPLETED') {
            // PENDING (an eCheck, a review): the webhook reports the end.
            return WebhookEvent::ignored();
        }

        return new WebhookEvent(
            WebhookEvent::SUCCEEDED,
            gatewayPaymentId: (string) $payment->gateway_payment_id,
            amount: self::toMinor($capture['amount']['value'] ?? '0'),
            currency: (string) ($capture['amount']['currency_code'] ?? ''),
            raw: ['capture_id' => (string) ($capture['id'] ?? ''), 'capture' => $capture],
        );
    }

    public function refund(Payment $payment, ?int $amount = null): void
    {
        // The capture, wherever its id arrived from: our own capture call,
        // or the PAYMENT.CAPTURE.COMPLETED webhook (stored under 'webhook').
        // It used to look in two places neither of which was ever written,
        // so every PayPal refund failed.
        $captureId = $payment->payload['webhook']['capture_id']
            ?? $payment->payload['capture_id']
            ?? $payment->payload['webhook']['resource']['id']
            ?? null;

        if ($captureId === null) {
            throw new RuntimeException('Payment has no PayPal capture id to refund.');
        }

        $body = $amount === null ? [] : [
            'amount' => [
                'value' => self::toDecimal($amount, $payment->currency),
                'currency_code' => $payment->currency,
            ],
        ];

        $this->client()
            ->post($this->base()."/v2/payments/captures/{$captureId}/refund", $body)
            ->throw();
    }

    /**
     * @param  array<string,mixed>  $event
     */
    protected function verifyWithPayPal(Request $request, array $event): void
    {
        $response = $this->client()->post($this->base().'/v1/notifications/verify-webhook-signature', [
            'auth_algo' => (string) $request->header('Paypal-Auth-Algo'),
            'cert_url' => (string) $request->header('Paypal-Cert-Url'),
            'transmission_id' => (string) $request->header('Paypal-Transmission-Id'),
            'transmission_sig' => (string) $request->header('Paypal-Transmission-Sig'),
            'transmission_time' => (string) $request->header('Paypal-Transmission-Time'),
            'webhook_id' => (string) config('services.paypal.webhook_id'),
            'webhook_event' => $event,
        ]);

        if (! $response->successful()
            || $response->json('verification_status') !== 'SUCCESS') {
            throw new InvalidWebhookException('PayPal webhook verification failed.');
        }
    }

    protected function client(): PendingRequest
    {
        return Http::withToken($this->accessToken())->withUserAgent('Doba/1.0');
    }

    protected function accessToken(): string
    {
        return (string) Cache::remember('doba:paypal:token', now()->addHours(7), function (): string {
            $response = Http::asForm()
                ->withBasicAuth(
                    (string) config('services.paypal.client_id'),
                    (string) config('services.paypal.secret')
                )
                ->post($this->base().'/v1/oauth2/token', ['grant_type' => 'client_credentials'])
                ->throw();

            return (string) $response->json('access_token');
        });
    }

    protected function base(): string
    {
        return config('services.paypal.mode') === 'live'
            ? 'https://api-m.paypal.com'
            : 'https://api-m.sandbox.paypal.com';
    }

    public static function toDecimal(int $minor, ?string $currency = null): string
    {
        // PayPal refuses decimals for a few currencies: "1000", not "1000.00".
        $whole = $currency !== null && in_array(strtoupper($currency), Money::WHOLE_AT_PAYPAL, true);

        return number_format($minor / 100, $whole ? 0 : 2, '.', '');
    }

    public static function toMinor(string $decimal): int
    {
        return (int) round(((float) $decimal) * 100);
    }
}
