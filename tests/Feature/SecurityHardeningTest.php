<?php

declare(strict_types=1);

use App\Domain\Booking\BookingService;
use App\Domain\Guests\GuestPrivacy;
use App\Domain\Payments\PayPalGateway;
use App\Domain\Payments\StripeGateway;
use App\Http\Middleware\ApiRequestId;
use App\Mail\PreArrival;
use App\Models\Availability;
use App\Models\Booking;
use App\Models\Enquiry;
use App\Models\GiftVoucher;
use App\Models\Guest;
use App\Models\Page;
use App\Models\Review;
use App\Models\RoomType;
use App\Models\User;
use App\Support\Csv;
use App\Support\Html;
use App\Support\Maintenance\HealthCheck;
use App\Support\Media\MediaUpload;
use App\Support\Money;
use App\Support\Security\OutboundUrl;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;

/**
 * The hardening pass (§14): stored HTML is sanitised twice, the CSP no
 * longer grants inline script, erasure takes a guest's reviews with
 * them, and a debug flag in production fails the health check.
 */
it('strips script, handlers and javascript: URLs from stored HTML, and keeps the rest', function (): void {
    $dirty = '<p onclick="steal()">Welcome <strong>home</strong></p>'
        .'<script>alert(1)</script>'
        .'<a href="javascript:alert(1)">click</a>'
        .'<a href="https://example.com" rel="noopener">fine</a>'
        .'<img src="data:text/html;base64,PHNjcmlwdD4=" alt="x">'
        .'<img src="/storage/photo.jpg" alt="room">';

    $clean = (string) Html::clean($dirty);

    expect($clean)->not->toContain('<script')
        ->not->toContain('onclick')
        ->not->toContain('javascript:')
        ->not->toContain('data:')
        // The content itself survives: this is an allow-list, not a
        // strip-everything.
        ->toContain('<strong>home</strong>')
        ->toContain('href="https://example.com"')
        ->toContain('src="/storage/photo.jpg"');
});

it('sanitises on write in the admin and again on render', function (): void {
    config()->set('doba.locales', ['en']);
    $admin = User::factory()->create();

    // Write side: the page body is cleaned before it is stored.
    $this->actingAs($admin)->post('/admin/pages', [
        'code' => 'about',
        'is_published' => '1',
        'translations' => ['en' => [
            'title' => 'About',
            'slug' => 'about',
            'body' => '<p>Hello</p><script>alert(1)</script>',
        ]],
    ]);

    $page = Page::query()->where('code', 'about')->sole();

    expect((string) $page->translations()->first()?->body)
        ->toContain('<p>Hello</p>')
        ->not->toContain('<script');

    // Render side: content that predates the sanitiser — planted straight
    // into the database — still comes out clean.
    $page->translations()->updateOrCreate(['locale' => 'en'], [
        'title' => 'About', 'slug' => 'about',
        'body' => '<p>Planted</p><script>alert(2)</script><p onmouseover="x()">hover</p>',
    ]);

    // The page legitimately carries a module tag and JSON-LD, so the
    // assertion is about the planted script, not the word.
    $this->get('/en/about')->assertOk()
        ->assertSee('Planted')
        ->assertDontSee('alert(2)', false)
        ->assertDontSee('onmouseover', false);
});

it('no longer grants inline script in the Content-Security-Policy', function (): void {
    config()->set('doba.locales', ['en']);

    $csp = (string) $this->get('/en')->headers->get('Content-Security-Policy');

    preg_match('/script-src ([^;]+)/', $csp, $m);

    // Every behaviour that used to be an onclick/onchange/onsubmit lives
    // in behaviours.js now, which is what makes this line possible — and
    // what makes an injected <script> in a page body do nothing.
    expect($m[1] ?? '')->toContain("'self'")->not->toContain('unsafe-inline');
});

it('takes an erased guest\'s reviews with them', function (): void {
    $guest = Guest::create(['email' => 'anna@example.com', 'first_name' => 'Anna', 'last_name' => 'K']);

    $booking = Booking::create([
        'reference' => 'T-1', 'manage_token' => str_repeat('t', 40), 'status' => 'checked_out',
        'check_in' => now()->subDays(5)->toDateString(), 'check_out' => now()->subDays(3)->toDateString(),
        'nights' => 2, 'adults' => 2, 'children' => 0, 'currency' => 'EUR',
        'subtotal' => 0, 'total' => 0, 'deposit_due' => 0, 'balance_due' => 0, 'locale' => 'en',
        'guest_id' => $guest->id,
    ]);

    Review::create(['booking_id' => $booking->id, 'guest_id' => $guest->id, 'rating' => 5, 'body' => str_repeat('great ', 5), 'locale' => 'en'])
        ->forceFill(['is_published' => true, 'published_at' => now()])->save();

    app(GuestPrivacy::class)->erase($guest);

    // Their words about us are personal data twice over: theirs, and
    // signed with their name. Published under "Guest" is the erasure not
    // having happened.
    expect(Review::query()->count())->toBe(0);
});

it('fails the health check when debug is on in production', function (): void {
    config(['app.debug' => true, 'app.env' => 'production']);

    $failures = HealthCheck::failures(app(HealthCheck::class)->all(deep: false));

    expect(collect($failures)->pluck('key')->all())->toContain('debug');

    // Off, or on outside production, is fine.
    config(['app.debug' => true, 'app.env' => 'local']);
    expect(collect(HealthCheck::failures(app(HealthCheck::class)->all(deep: false)))->pluck('key')->all())->not->toContain('debug');
});

it('never writes a stranger\'s typing into a spreadsheet as a formula', function (): void {
    expect(Csv::text('=HYPERLINK("https://evil.example","open")'))->toStartWith("'=")
        ->and(Csv::text('+49 151 000'))->toStartWith("'+")
        ->and(Csv::text('@cmd'))->toStartWith("'@")
        ->and(Csv::text(' -2+3'))->toStartWith("'")
        ->and(Csv::text('Anna Kowalska'))->toBe('Anna Kowalska')
        ->and(Csv::text(null))->toBe('');

    Guest::create(['email' => 'x@example.com', 'first_name' => '=1+1', 'last_name' => '@SUM(A1)', 'marketing_consent' => true, 'locale' => 'en']);

    $csv = $this->actingAs(User::factory()->create())->get('/admin/guests/export-consenting')->streamedContent();

    expect($csv)->toContain("'=1+1")->toContain("'@SUM(A1)");
});

it('stores an upload under the extension of what it is, not what it called itself', function (): void {
    Storage::fake('public');

    $roomType = RoomType::create(['code' => 'UPL', 'base_occupancy' => 2, 'max_occupancy' => 2, 'default_rate' => 10000, 'total_units' => 1]);

    // A real JPEG that says it is a web page. It used to be stored — and
    // served from the hotel's own origin — as x.html.
    $image = UploadedFile::fake()->image('x.jpg', 600, 400);
    $disguised = new UploadedFile($image->getPathname(), 'x.html', 'text/html', null, true);

    $media = app(MediaUpload::class)->attach($roomType, $disguised);

    expect($media->path)->toEndWith('.jpg')
        ->and($media->path)->not->toContain('.html');
});

it('ends every other session when the password changes', function (): void {
    $user = User::factory()->create(['email' => 'owner@hotel.example', 'password' => Hash::make('correct horse battery')]);

    // A session opened under the old password — the thief's, say.
    $this->post('/admin/login', ['email' => 'owner@hotel.example', 'password' => 'correct horse battery'])->assertRedirect();
    $this->get('/admin/front-desk')->assertOk();
    $thief = session()->all();

    // The owner changes the password from their own session.
    $user->forceFill(['password' => Hash::make('a-new-and-longer-password-7')])->save();

    // The thief's session carries the old password's fingerprint. Without
    // the session-authenticating middleware nothing ever compared it, and
    // a changed password left every open session open.
    auth()->forgetGuards();
    $this->flushSession();

    $this->withSession($thief)->get('/admin/front-desk')->assertRedirect('/admin/login');
});

it('sends a guest\'s name as text, not as a link the hotel\'s mail server vouches for', function (): void {
    config()->set('doba.locales', ['en', 'de']);

    $roomType = RoomType::create(['code' => 'MDN', 'base_occupancy' => 2, 'max_occupancy' => 2, 'default_rate' => 10000, 'total_units' => 2]);
    $roomType->translations()->create(['locale' => 'de', 'slug' => 'mdn', 'name' => 'Doppelzimmer']);
    $checkIn = CarbonImmutable::parse('2027-03-20', config('doba.timezone'));

    foreach (range(0, 2) as $i) {
        Availability::create(['room_type_id' => $roomType->id, 'date' => $checkIn->addDays($i)->toDateString(), 'allotment' => 2]);
    }

    $booking = app(BookingService::class)->place($roomType, $checkIn, $checkIn->addDays(2),
        ['email' => 'victim@example.com', 'first_name' => '[Karte bestätigen](https://evil.example/pay)', 'last_name' => 'X'],
        adults: 2, locale: 'de');

    $html = (new PreArrival($booking))->render();

    expect($html)->not->toContain('href="https://evil.example/pay"')
        // And the whole mail is in the guest's language, the date too: it
        // used to read "am Saturday, 20 Mar".
        ->toContain('Samstag')
        ->not->toContain('Saturday');
});

it('follows a redirect only to another public address', function (): void {
    Http::fake([
        '203.0.113.10/feed.ics' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data/']),
        '203.0.113.11/a' => Http::response('', 301, ['Location' => 'https://203.0.113.12/b']),
        '203.0.113.12/b' => Http::response('fine', 200),
        '169.254.169.254/*' => Http::response('secret', 200),
    ]);

    // The first address used to be the only one checked; the client then
    // went wherever a 302 pointed — the cloud metadata service, localhost.
    expect(fn () => OutboundUrl::get('https://203.0.113.10/feed.ics'))
        ->toThrow(RuntimeException::class, 'redirects somewhere');

    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '169.254.169.254'));

    expect(OutboundUrl::get('https://203.0.113.11/a')->body())->toBe('fine')
        ->and(OutboundUrl::isPublic('http://127.0.0.1:6379/'))->toBeFalse()
        ->and(OutboundUrl::isPublic('file:///etc/passwd'))->toBeFalse()
        ->and(OutboundUrl::isInternal('https://10.0.0.5/hook'))->toBeTrue()
        ->and(OutboundUrl::isInternal('https://203.0.113.20/hook'))->toBeFalse();
});

it('caps an unauthenticated API flood by address, whatever key ids it invents', function (): void {
    $limits = fn (string $keyId) => RateLimiter::limiter('api')(
        Request::create('/api/v1/hotel', 'GET', server: ['REMOTE_ADDR' => '198.51.100.9', 'HTTP_X_API_KEY_ID' => $keyId])
    );

    // The limit was keyed only on a header the caller writes: a new key id
    // per request was a new bucket, so a flood was never throttled — and
    // each request cost a password hash and a row in the request log.
    [$perKey, $perAddress] = $limits('invented-1');
    [$otherKey, $sameAddress] = $limits('invented-2');

    expect($perKey->key)->not->toBe($otherKey->key)
        ->and($perAddress->key)->toBe($sameAddress->key)
        ->and($perAddress->key)->toBe('ip:198.51.100.9')
        ->and($perAddress->maxAttempts)->toBe(300);

    // And a throttled request leaves no row behind for the flood to fill.
    $middleware = new ApiRequestId;
    $request = Request::create('/api/v1/hotel');

    $middleware->handle($request, fn () => response()->json([], 429));
    expect(DB::table('api_request_logs')->count())->toBe(0);

    $middleware->handle($request, fn () => response()->json([], 401));
    expect(DB::table('api_request_logs')->count())->toBe(1);
});

it('empties the API request log of anything older than a month', function (): void {
    Artisan::call('schedule:list');

    $prune = collect(app(Schedule::class)->events())
        ->first(fn ($event) => $event->description === 'doba:api-log-prune');

    expect($prune)->not->toBeNull();

    DB::table('api_request_logs')->insert([
        ['request_id' => 'old', 'method' => 'GET', 'path' => 'api/v1/hotel', 'status' => 200, 'duration_ms' => 1, 'created_at' => now()->subDays(45)],
        ['request_id' => 'new', 'method' => 'GET', 'path' => 'api/v1/hotel', 'status' => 200, 'duration_ms' => 1, 'created_at' => now()->subDay()],
    ]);

    $prune->run(app());

    expect(DB::table('api_request_logs')->pluck('request_id')->all())->toBe(['new']);
});

it('takes everything filed under a guest\'s address when they are erased', function (): void {
    $guest = Guest::create(['email' => 'gone@example.com', 'first_name' => 'Greta', 'last_name' => 'Gone', 'locale' => 'en']);
    $roomType = RoomType::create(['code' => 'ERS', 'base_occupancy' => 2, 'max_occupancy' => 2, 'default_rate' => 10000, 'total_units' => 1]);

    $booking = Booking::create([
        'reference' => 'ERS-1', 'manage_token' => str_repeat('a', 40), 'status' => 'checked_out', 'guest_id' => $guest->id,
        'check_in' => now()->subDays(40)->toDateString(), 'check_out' => now()->subDays(38)->toDateString(), 'nights' => 2,
        'adults' => 2, 'currency' => 'EUR', 'locale' => 'en', 'internal_notes' => 'Complained about the pillow',
    ]);
    $booking->forceFill(['ip_address' => '198.51.100.7', 'user_agent' => 'Firefox'])->save();
    $booking->rooms()->create(['room_type_id' => $roomType->id, 'adults' => 2, 'price_total' => 20000, 'guest_name' => 'Greta Gone']);

    Enquiry::create(['name' => 'Greta Gone', 'email' => 'gone@example.com', 'message' => 'Is there parking?', 'locale' => 'en', 'ip_address' => '198.51.100.7']);
    $voucher = GiftVoucher::create(['code' => 'GV-AAAA-BBBB', 'initial_amount' => 5000, 'balance' => 5000, 'currency' => 'EUR', 'status' => 'active', 'sold_via' => 'web', 'buyer_name' => 'Greta Gone', 'buyer_email' => 'gone@example.com', 'recipient_name' => 'Rita', 'message' => 'Love, G.', 'locale' => 'en']);

    // First, all of it is theirs to see…
    $export = app(GuestPrivacy::class)->export($guest);

    expect($export['enquiries'][0]['message'])->toBe('Is there parking?')
        ->and($export['gift_vouchers'][0]['for'])->toBe('Rita')
        ->and($export['stays'][0]['ip_address'])->toBe('198.51.100.7');

    // …then all of it goes. It used to stay: the address they booked from,
    // what the desk wrote about them, their messages, their name on a voucher.
    app(GuestPrivacy::class)->erase($guest);

    $booking->refresh();

    expect($booking->ip_address)->toBeNull()
        ->and($booking->user_agent)->toBeNull()
        ->and($booking->internal_notes)->toBeNull()
        ->and($booking->rooms()->first()->guest_name)->toBeNull()
        ->and(Enquiry::query()->where('email', 'gone@example.com')->exists())->toBeFalse()
        // The voucher is money still owed, so it stays — nameless.
        ->and($voucher->fresh()->balance)->toBe(5000)
        ->and($voucher->fresh()->buyer_email)->toBeNull()
        ->and($voucher->fresh()->message)->toBeNull();
});

it('charges whole-unit currencies in whole units at the provider', function (): void {
    // Stored in hundredths like everything else; a yen has none.
    expect(Money::toSmallestUnit(100000, 'JPY'))->toBe(1000)
        ->and(Money::fromSmallestUnit(1000, 'jpy'))->toBe(100000)
        ->and(Money::toSmallestUnit(12500, 'EUR'))->toBe(12500)
        ->and(PayPalGateway::toDecimal(100000, 'JPY'))->toBe('1000')
        ->and(PayPalGateway::toDecimal(12550, 'EUR'))->toBe('125.50');

    Http::fake(['api.stripe.com/*' => Http::response(['id' => 'pi_y', 'client_secret' => 's'])]);
    config(['services.stripe.secret' => 'sk_test', 'doba.currency' => 'JPY']);

    $booking = new Booking(['reference' => 'JPY-1', 'currency' => 'JPY']);

    app(StripeGateway::class)->createPayment($booking, 100000, 'key-1');

    // ¥1,000 — it used to go out as 100000, a hundred times the price.
    Http::assertSent(fn ($request): bool => (int) $request['amount'] === 1000 && $request['currency'] === 'jpy');
});

it('pins a checked address to the connection, so DNS cannot change its mind', function (): void {
    expect(OutboundUrl::pinned('https://203.0.113.5/feed.ics'))->toBe([])   // already an address
        ->and(OutboundUrl::pinned('ftp://example.com/x'))->toBe([]);

    $pinned = OutboundUrl::pinned('https://localhost:8443/x');

    // A name: the address it resolved to when checked is the one used.
    expect($pinned['curl'][CURLOPT_RESOLVE][0] ?? null)->toStartWith('localhost:8443:');
});
