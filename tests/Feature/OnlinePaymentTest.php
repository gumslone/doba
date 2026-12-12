<?php

declare(strict_types=1);

use App\Domain\Booking\BookingService;
use App\Domain\Payments\GatewayRegistry;
use App\Domain\Payments\PaymentService;
use App\Domain\Payments\PayPalGateway;
use App\Domain\Payments\WebhookEvent;
use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Mail\BookingConfirmed;
use App\Models\Availability;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\PromoCode;
use App\Models\RoomType;
use App\Support\Hotel\Clock;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

/**
 * Paying online, end to end (§8).
 *
 * Every gateway had a signed webhook and a passing test, and none of them
 * could be paid through: the pay page found no link for PayPal, LiqPay or
 * Coinbase, nothing mounted Stripe's card form, PayPal orders were never
 * captured — and a payment that outlasted its hold was kept on a
 * cancelled booking.
 */
function onlineRoom(int $units = 1): RoomType
{
    $type = RoomType::create(['code' => 'ONL-'.uniqid(), 'base_occupancy' => 2, 'max_occupancy' => 2, 'default_rate' => 10000, 'total_units' => $units]);
    $type->translations()->create(['locale' => 'en', 'slug' => strtolower($type->code), 'name' => 'Double']);

    foreach (range(0, 20) as $i) {
        Availability::create(['room_type_id' => $type->id, 'date' => Clock::today()->addDays($i)->toDateString(), 'allotment' => $units]);
    }

    return $type;
}

/** A pending two-night booking (200.00) with its payment initiated. */
function onlineBooking(string $gateway, ?RoomType $type = null): Booking
{
    $checkIn = Clock::today()->addDays(10);

    $booking = app(BookingService::class)->place(
        $type ?? onlineRoom(), $checkIn, $checkIn->addDays(2),
        ['email' => 'payer@example.com', 'first_name' => 'Pia', 'last_name' => 'Payer'], adults: 2,
    );

    app(PaymentService::class)->initiate(GatewayRegistry::make($gateway), $booking);

    return $booking->fresh();
}

function onlinePayUrl(Booking $booking, string $page = 'pay'): string
{
    return "/en/booking/{$page}/{$booking->reference}/{$booking->manage_token}";
}

function stripeWebhook(string $intent = 'pi_123', int $amount = 20000): array
{
    $payload = (string) json_encode([
        'type' => 'payment_intent.succeeded',
        'data' => ['object' => ['id' => $intent, 'amount_received' => $amount, 'currency' => 'eur']],
    ]);
    $timestamp = now()->timestamp;

    return [$payload, [
        'HTTP_STRIPE_SIGNATURE' => 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$payload, 'whsec_test'),
        'CONTENT_TYPE' => 'application/json',
    ]];
}

beforeEach(function (): void {
    config()->set('doba.locales', ['en', 'de']);
    config()->set('services.stripe.key', 'pk_test');
    config()->set('services.stripe.secret', 'sk_test');
    config()->set('services.stripe.webhook_secret', 'whsec_test');
    config()->set('services.liqpay.public_key', 'pub_test');
    config()->set('services.liqpay.private_key', 'priv_test');
    config()->set('services.coinbase.webhook_secret', 'cb_secret');
    config()->set('services.paypal.client_id', 'pp_id');
    config()->set('services.paypal.secret', 'pp_secret');
    config()->set('services.paypal.webhook_id', 'wh_id');
    Mail::fake();

    Http::fake([
        'api.stripe.com/v1/payment_intents' => Http::response(['id' => 'pi_123', 'client_secret' => 'pi_123_secret']),
        'api.stripe.com/v1/refunds' => Http::response(['id' => 're_1']),
        '*/v1/oauth2/token' => Http::response(['access_token' => 'tok']),
        '*/v2/checkout/orders' => Http::response([
            'id' => 'ORDER1',
            // The real order response lists "self" first.
            'links' => [
                ['rel' => 'self', 'href' => 'https://api.paypal.test/v2/checkout/orders/ORDER1'],
                ['rel' => 'approve', 'href' => 'https://paypal.test/approve?token=ORDER1'],
            ],
        ]),
        '*/v2/checkout/orders/ORDER1/capture' => Http::response([
            'id' => 'ORDER1', 'status' => 'COMPLETED',
            'purchase_units' => [['payments' => ['captures' => [[
                'id' => 'CAPTURE1', 'status' => 'COMPLETED',
                'amount' => ['value' => '200.00', 'currency_code' => 'EUR'],
            ]]]]],
        ]),
        '*/v2/payments/captures/CAPTURE1/refund' => Http::response(['id' => 'REFUND1', 'status' => 'COMPLETED']),
        'api.commerce.coinbase.com/*' => Http::response(['data' => ['id' => 'charge_1', 'hosted_url' => 'https://commerce.coinbase.test/charges/charge_1']]),
    ]);
});

it('gives the guest somewhere to pay, whichever provider the hotel uses', function (string $gateway, string $expected): void {
    config()->set('doba.payment.gateway', $gateway);

    $booking = onlineBooking($gateway);

    // The page used to look for the link inside each provider's own
    // response, found it for none of them, and showed an empty card form.
    $this->get(onlinePayUrl($booking))
        ->assertOk()
        ->assertSee($expected, false)
        ->assertSee(__('booking.pay_redirect'))
        ->assertDontSee('id="payment-element"', false);
})->with([
    'PayPal' => ['paypal', 'https://paypal.test/approve?token=ORDER1'],
    'LiqPay' => ['liqpay', 'https://www.liqpay.ua/api/3/checkout?data='],
    'Coinbase' => ['coinbase', 'https://commerce.coinbase.test/charges/charge_1'],
]);

it('sends the guest back to their own booking, not to the home page', function (): void {
    $booking = onlineBooking('liqpay');
    parse_str((string) parse_url((string) Payment::query()->sole()->payload['approval_url'], PHP_URL_QUERY), $query);
    $params = json_decode((string) base64_decode((string) $query['data']), true);

    expect($params['result_url'])->toContain('/en/booking/confirmation/'.$booking->reference.'/'.$booking->manage_token);

    onlineBooking('paypal');

    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/v2/checkout/orders')
        && str_contains((string) ($request['application_context']['return_url'] ?? ''), '/en/booking/confirmation/'));
});

it('puts a working card form on the page for Stripe, and lets Stripe\'s script in only there', function (): void {
    config()->set('doba.payment.gateway', 'stripe');

    $booking = onlineBooking('stripe');

    $response = $this->get(onlinePayUrl($booking))
        ->assertOk()
        ->assertSee('data-stripe-form', false)
        ->assertSee('data-client-secret="pi_123_secret"', false)
        ->assertSee('data-publishable-key="pk_test"', false)
        ->assertSee(__('booking.pay_now'));

    $csp = (string) $response->headers->get('Content-Security-Policy');

    expect($csp)->toContain('script-src \'self\' https://js.stripe.com')
        ->toContain('https://hooks.stripe.com')
        ->toContain('connect-src \'self\' https://api.stripe.com')
        ->not->toContain('unsafe-eval');

    // Something actually mounts it now.
    expect(file_get_contents(resource_path('js/pay.js')))->toContain('https://js.stripe.com/v3/')
        ->and(file_get_contents(resource_path('js/app.js')))->toContain('initPay()');

    // A hotel that does not use Stripe opens nothing to it.
    config()->set('doba.payment.gateway', 'manual');

    expect((string) $this->get('/en')->headers->get('Content-Security-Policy'))->not->toContain('stripe');
});

it('captures a PayPal order when the guest comes back, and confirms on PayPal\'s own answer', function (): void {
    config()->set('doba.payment.gateway', 'paypal');

    $booking = onlineBooking('paypal');

    // An approved order is not a payment: nothing was ever captured, so
    // nothing was charged and no "completed" event was ever sent.
    $this->get(onlinePayUrl($booking, 'confirmation').'?token=ORDER1&PayerID=P1')
        ->assertOk()
        ->assertSee(__('booking.confirmed_heading'));

    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/v2/checkout/orders/ORDER1/capture'));

    $payment = Payment::query()->where('gateway', 'paypal')->sole();

    expect($booking->fresh()->status)->toBe(BookingStatus::Confirmed)
        ->and($booking->fresh()->paid_amount)->toBe(20000)
        ->and($payment->status)->toBe(PaymentStatus::Paid)
        ->and($payment->payload['webhook']['capture_id'])->toBe('CAPTURE1');

    // The webhook that follows finds it done.
    Http::fake(['*/v1/notifications/verify-webhook-signature' => Http::response(['verification_status' => 'SUCCESS'])]);

    $this->postJson('/webhooks/paypal', [
        'event_type' => 'PAYMENT.CAPTURE.COMPLETED',
        'resource' => ['id' => 'CAPTURE1', 'amount' => ['value' => '200.00', 'currency_code' => 'EUR'], 'supplementary_data' => ['related_ids' => ['order_id' => 'ORDER1']]],
    ])->assertOk();

    expect($booking->fresh()->paid_amount)->toBe(20000);

    // And it can be refunded: the capture id used to be looked for where
    // nothing ever wrote it.
    app(PaymentService::class)->refund(GatewayRegistry::make('paypal'), $payment, 5000);

    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/v2/payments/captures/CAPTURE1/refund')
        && $request['amount']['value'] === '50.00');
});

it('treats an order PayPal has not let us capture as not paid', function (): void {
    $gateway = new class extends PayPalGateway
    {
        public function captureOnReturn(Payment $payment): WebhookEvent
        {
            return WebhookEvent::ignored();
        }
    };
    app()->instance(PayPalGateway::class, $gateway);

    $booking = onlineBooking('paypal');

    $this->get(onlinePayUrl($booking, 'confirmation').'?token=ORDER1')->assertOk();

    expect($booking->fresh()->status)->toBe(BookingStatus::Pending)
        ->and($booking->fresh()->paid_amount)->toBe(0);
});

it('gives the room back to a guest whose payment outlasted the hold', function (): void {
    $booking = onlineBooking('stripe');

    // The bank's 3-D Secure page took its time; the release job did not.
    $this->travel((int) config('doba.booking.hold_minutes') + 5)->minutes();
    $this->artisan('holds:release')->assertSuccessful();

    expect($booking->fresh()->status)->toBe(BookingStatus::Cancelled);

    [$payload, $server] = stripeWebhook();
    $this->call('POST', '/webhooks/stripe', [], [], [], $server, $payload)->assertOk();

    $booking->refresh();

    // It used to end here as a paid payment on a cancelled booking: no
    // room, no refund, and nobody told.
    expect($booking->status)->toBe(BookingStatus::Confirmed)
        ->and($booking->paid_amount)->toBe(20000)
        ->and($booking->balance_due)->toBe(0)
        ->and($booking->cancelled_at)->toBeNull()
        ->and(Availability::query()->where('date', $booking->check_in->toDateString())->where('room_type_id', $booking->rooms->first()->room_type_id)->first()->booked)->toBe(1);

    Mail::assertQueued(BookingConfirmed::class);
    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/v1/refunds'));
});

it('refunds the late payment when the room really has gone to somebody else', function (): void {
    $type = onlineRoom();
    $booking = onlineBooking('stripe', $type);

    $this->travel((int) config('doba.booking.hold_minutes') + 5)->minutes();
    $this->artisan('holds:release')->assertSuccessful();

    // The only unit is sold while the first guest is still at their bank.
    $other = app(BookingService::class)->place($type, $booking->check_in, $booking->check_out,
        ['email' => 'other@example.com', 'first_name' => 'O', 'last_name' => 'Other'], adults: 2);
    app(BookingService::class)->transition($other, BookingStatus::Confirmed, 'test');

    [$payload, $server] = stripeWebhook();
    $this->call('POST', '/webhooks/stripe', [], [], [], $server, $payload)->assertOk();

    Http::assertSent(fn ($request): bool => str_contains($request->url(), '/v1/refunds'));

    expect($booking->fresh()->status)->toBe(BookingStatus::Cancelled)
        ->and($booking->fresh()->paid_amount)->toBe(0)
        ->and($booking->fresh()->balance_due)->toBe(0)
        ->and(Payment::query()->where('type', 'deposit')->where('booking_id', $booking->id)->sole()->status)->toBe(PaymentStatus::Refunded)
        ->and($other->fresh()->status)->toBe(BookingStatus::Confirmed);
});

it('does not reinstate a booking the guest cancelled themselves', function (): void {
    $booking = onlineBooking('stripe');

    $this->post("/en/booking/manage/{$booking->reference}/{$booking->manage_token}/cancel");
    expect($booking->fresh()->status)->toBe(BookingStatus::Cancelled);

    [$payload, $server] = stripeWebhook();
    $this->call('POST', '/webhooks/stripe', [], [], [], $server, $payload)->assertOk();

    Http::assertSent(fn ($request): bool => str_contains($request->url(), '/v1/refunds'));

    expect($booking->fresh()->status)->toBe(BookingStatus::Cancelled)
        ->and($booking->fresh()->paid_amount)->toBe(0);
});

it('finishes a confirmation that a crash interrupted, when the provider retries', function (): void {
    $booking = onlineBooking('stripe');
    $payment = Payment::query()->sole();

    // The money was credited and the process died before the booking was
    // confirmed. A retry used to stop at "already paid" — and the paid
    // booking was then released as unpaid.
    $payment->update(['status' => PaymentStatus::Paid, 'paid_at' => now()]);
    $booking->forceFill(['paid_amount' => 20000, 'balance_due' => 0])->save();

    [$payload, $server] = stripeWebhook();
    $this->call('POST', '/webhooks/stripe', [], [], [], $server, $payload)->assertOk();

    expect($booking->fresh()->status)->toBe(BookingStatus::Confirmed)
        ->and($booking->fresh()->paid_amount)->toBe(20000);   // credited once
});

it('confirms a stay with nothing to pay without asking the provider for a payment of zero', function (): void {
    config()->set('doba.payment.gateway', 'stripe');

    $type = onlineRoom();
    $checkIn = Clock::today()->addDays(10);
    $code = PromoCode::create(['code' => 'FREE', 'discount_type' => 'percent', 'value' => 10000]);

    $this->post('/en/booking', [
        'room_type' => $type->id,
        'check_in' => $checkIn->toDateString(),
        'check_out' => $checkIn->addDays(2)->toDateString(),
        'adults' => 2, 'children' => 0,
        'first_name' => 'Fred', 'last_name' => 'Free', 'email' => 'fred@example.com',
        'terms' => '1', 'promo_code' => $code->code,
    ])->assertRedirect();

    $booking = Booking::query()->latest('id')->first();

    // Stripe refuses an amount of zero; that used to be a 500 after the
    // room was already held.
    expect($booking->total)->toBe(0)
        ->and($booking->status)->toBe(BookingStatus::Confirmed);

    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'payment_intents'));
});
