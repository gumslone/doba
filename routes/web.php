<?php

declare(strict_types=1);

use App\Http\Controllers\Admin\AdminApiClientController;
use App\Http\Controllers\Admin\AdminAvailabilityController;
use App\Http\Controllers\Admin\AdminBookingController;
use App\Http\Controllers\Admin\AdminChannelController;
use App\Http\Controllers\Admin\AdminDirectoryController;
use App\Http\Controllers\Admin\AdminEnquiryController;
use App\Http\Controllers\Admin\AdminEventController;
use App\Http\Controllers\Admin\AdminExtraController;
use App\Http\Controllers\Admin\AdminFrontDeskController;
use App\Http\Controllers\Admin\AdminGoogleRatesController;
use App\Http\Controllers\Admin\AdminGuestController;
use App\Http\Controllers\Admin\AdminHousekeepingController;
use App\Http\Controllers\Admin\AdminInvoiceController;
use App\Http\Controllers\Admin\AdminMailController;
use App\Http\Controllers\Admin\AdminMailWordingController;
use App\Http\Controllers\Admin\AdminPageController;
use App\Http\Controllers\Admin\AdminPromoCodeController;
use App\Http\Controllers\Admin\AdminRatePlanController;
use App\Http\Controllers\Admin\AdminReportController;
use App\Http\Controllers\Admin\AdminReviewController;
use App\Http\Controllers\Admin\AdminRoomController;
use App\Http\Controllers\Admin\AdminRoomTypeController;
use App\Http\Controllers\Admin\AdminSeasonController;
use App\Http\Controllers\Admin\AdminSecurityController;
use App\Http\Controllers\Admin\AdminSettingsController;
use App\Http\Controllers\Admin\AdminStaffController;
use App\Http\Controllers\Admin\AdminUpdateController;
use App\Http\Controllers\Admin\AdminVenueController;
use App\Http\Controllers\Admin\AdminVoucherController;
use App\Http\Controllers\Admin\AuthController;
use App\Http\Controllers\Admin\PasswordResetController;
use App\Http\Controllers\Admin\PhotoController;
use App\Http\Controllers\Admin\StyleController;
use App\Http\Controllers\BookingController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\EventController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\IcalController;
use App\Http\Controllers\Install\InstallController;
use App\Http\Controllers\PageController;
use App\Http\Controllers\PaymentWebhookController;
use App\Http\Controllers\RoomTypeController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\VenueController;
use App\Http\Controllers\VoucherController;
use App\Http\Middleware\DemoGuard;
use App\Http\Middleware\SetAdminLocale;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\StaffAccess;
use App\Support\Routing\Localization;
use App\Support\Security\Access;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Public site
|--------------------------------------------------------------------------
|
| Routes are registered once per locale, with the locale as both the URL
| prefix and the route-name prefix ("de.rooms.show"). The *path segment* is
| translated too — /de/zimmer, /en/rooms — because a German URL containing
| the English word for the thing it sells is a URL that ranks for nothing.
|
| Registration order is load-bearing. The CMS catch-all is a single-segment
| {slug}, so if the prefix-less default locale were registered first it
| would match "/de" before the German group ever saw it. Prefixed groups
| first, prefix-less default last.
|
*/

/*
| The first-run wizard (§16). Outside every locale group: it runs before
| there are locales, a database or a user, and EnsureInstalled 404s the
| whole prefix the moment an install completes.
*/
Route::middleware('web')->group(function (): void {
    Route::get('install', [InstallController::class, 'index'])->name('install');
    Route::post('install', [InstallController::class, 'authenticate'])->name('install.authenticate');
    Route::get('install/{step}', [InstallController::class, 'step'])->name('install.step');
    Route::post('install/{step}', [InstallController::class, 'submit'])->name('install.submit');
});

Route::get('sitemap.xml', SitemapController::class)->name('sitemap');
Route::get('robots.txt', [SitemapController::class, 'robots'])->name('robots');

// Directory listing (§21) lives in routes/directory.php, registered
// without the web group: see the note there.

// Never localised and never in the sitemap: a machine subscribes to it,
// and the token in the path is what stands in for a login (§9).
Route::get('ical/{roomType}/{token}.ics', [IcalController::class, 'show'])
    ->whereNumber('roomType')
    ->name('ical');

/*
| Provider webhooks (§8). CSRF-exempt (see bootstrap/app.php) because the
| caller is Stripe/PayPal/LiqPay/Coinbase, not a browser — each request
| authenticates by its own signature scheme instead, verified in the
| gateway before anything is acted on.
*/
Route::post('webhooks/stripe', [PaymentWebhookController::class, 'stripe'])->name('webhooks.stripe');
Route::post('webhooks/paypal', [PaymentWebhookController::class, 'paypal'])->name('webhooks.paypal');
Route::post('webhooks/liqpay', [PaymentWebhookController::class, 'liqpay'])->name('webhooks.liqpay');
Route::post('webhooks/coinbase', [PaymentWebhookController::class, 'coinbase'])->name('webhooks.coinbase');

/*
| The pre-Filament admin area. Locale-less on purpose: staff URLs are not
| content, and 'admin' is a RESERVED segment no CMS slug can claim.
*/
Route::prefix('admin')->middleware(SetAdminLocale::class)->group(function (): void {
    Route::middleware('guest')->group(function (): void {
        Route::get('login', [AuthController::class, 'showLogin'])->name('admin.login');
        Route::get('login/2fa', [AuthController::class, 'challenge'])->name('admin.login.2fa');
        Route::post('login/2fa', [AuthController::class, 'verify'])
            ->middleware('throttle:10,1')
            ->name('admin.login.2fa.verify');
        Route::post('login', [AuthController::class, 'login'])
            ->middleware('throttle:10,1')
            ->name('admin.login.submit');

        // The way back in without a shell (§14). Throttled hard: each
        // request is a mail sent to somebody.
        Route::get('forgot', [PasswordResetController::class, 'request'])->name('admin.forgot');
        Route::post('forgot', [PasswordResetController::class, 'send'])
            ->middleware('throttle:5,10')
            ->name('admin.forgot.send');
        Route::get('reset/{token}', [PasswordResetController::class, 'edit'])->name('admin.reset');
        Route::post('reset', [PasswordResetController::class, 'update'])
            ->middleware('throttle:10,10')
            ->name('admin.reset.update');

        // A new colleague's first password. The signature is the proof
        // the link came from an owner; nothing else on it is secret.
        Route::middleware('signed:relative')->group(function (): void {
            Route::get('invite/{user}', [PasswordResetController::class, 'invitation'])->name('admin.invite');
            Route::post('invite/{user}', [PasswordResetController::class, 'accept'])->name('admin.invite.accept');
        });
    });

    // auth.session: every request checks that the session was opened under
    // the password the account has now. Without it logoutOtherDevices()
    // did nothing, and changing a stolen password left the thief logged in.
    //
    // StaffAccess: what this person's role may open, decided by route
    // name in App\Support\Security\Access.
    Route::middleware(['auth', 'auth.session', StaffAccess::class, DemoGuard::class])->group(function (): void {
        Route::post('logout', [AuthController::class, 'logout'])->name('admin.logout');
        Route::get('/', fn (Request $request) => redirect(Access::home($request->user())))->name('admin.home');

        Route::get('staff', [AdminStaffController::class, 'index'])->name('admin.staff');
        Route::post('staff', [AdminStaffController::class, 'store'])->name('admin.staff.store');
        Route::post('staff/{user}', [AdminStaffController::class, 'update'])->name('admin.staff.update');
        Route::post('staff/{user}/disable', [AdminStaffController::class, 'disable'])->name('admin.staff.disable');
        Route::post('staff/{user}/enable', [AdminStaffController::class, 'enable'])->name('admin.staff.enable');
        Route::post('staff/{user}/invite', [AdminStaffController::class, 'resend'])->name('admin.staff.invite');
        Route::post('staff/{user}/2fa', [AdminStaffController::class, 'resetTwoFactor'])->name('admin.staff.2fa');

        Route::get('pages', [AdminPageController::class, 'index'])->name('admin.pages');
        Route::get('pages/create', [AdminPageController::class, 'create'])->name('admin.pages.create');
        Route::post('pages', [AdminPageController::class, 'store'])->name('admin.pages.store');
        Route::get('pages/{page}/edit', [AdminPageController::class, 'edit'])->name('admin.pages.edit');
        Route::put('pages/{page}', [AdminPageController::class, 'update'])->name('admin.pages.update');
        Route::delete('pages/{page}', [AdminPageController::class, 'destroy'])->name('admin.pages.destroy');

        Route::get('events', [AdminEventController::class, 'index'])->name('admin.events');
        Route::get('events/create', [AdminEventController::class, 'create'])->name('admin.events.create');
        Route::post('events', [AdminEventController::class, 'store'])->name('admin.events.store');
        Route::get('events/{event}/edit', [AdminEventController::class, 'edit'])->name('admin.events.edit');
        Route::put('events/{event}', [AdminEventController::class, 'update'])->name('admin.events.update');
        Route::delete('events/{event}', [AdminEventController::class, 'destroy'])->name('admin.events.destroy');

        Route::get('styles', [StyleController::class, 'edit'])->name('admin.styles');
        Route::put('styles', [StyleController::class, 'update'])->name('admin.styles.update');

        Route::get('availability', [AdminAvailabilityController::class, 'index'])->name('admin.availability');
        Route::put('availability', [AdminAvailabilityController::class, 'update'])->name('admin.availability.update');

        Route::get('api', [AdminApiClientController::class, 'index'])->name('admin.api');
        Route::post('api', [AdminApiClientController::class, 'store'])->name('admin.api.store');
        Route::delete('api/{api}', [AdminApiClientController::class, 'destroy'])->name('admin.api.destroy');

        Route::get('directory', [AdminDirectoryController::class, 'edit'])->name('admin.directory');
        Route::post('directory', [AdminDirectoryController::class, 'update'])->name('admin.directory.update');
        Route::post('directory/announce', [AdminDirectoryController::class, 'announce'])->name('admin.directory.announce');

        Route::get('security', [AdminSecurityController::class, 'edit'])->name('admin.security');
        Route::post('security/2fa/enable', [AdminSecurityController::class, 'enable'])->name('admin.security.2fa.enable');
        Route::post('security/2fa/disable', [AdminSecurityController::class, 'disable'])->name('admin.security.2fa.disable');
        Route::post('security/2fa/recovery', [AdminSecurityController::class, 'regenerateCodes'])->name('admin.security.2fa.recovery');
        Route::post('security/password', [AdminSecurityController::class, 'changePassword'])->name('admin.security.password');
        Route::post('security/locale', [AdminSecurityController::class, 'locale'])->name('admin.security.locale');

        Route::get('settings', [AdminSettingsController::class, 'edit'])->name('admin.settings');
        Route::post('settings', [AdminSettingsController::class, 'update'])->name('admin.settings.update');

        Route::get('mail', [AdminMailController::class, 'edit'])->name('admin.mail');
        Route::put('mail', [AdminMailController::class, 'update'])->name('admin.mail.update');
        Route::post('mail/test', [AdminMailController::class, 'test'])->name('admin.mail.test');
        Route::post('mail/confirm', [AdminMailController::class, 'confirm'])->name('admin.mail.confirm');
        Route::get('mail/wording', [AdminMailWordingController::class, 'edit'])->name('admin.mail.wording');
        Route::put('mail/wording', [AdminMailWordingController::class, 'update'])->name('admin.mail.wording.update');

        Route::get('update', [AdminUpdateController::class, 'index'])->name('admin.update');
        Route::post('update', [AdminUpdateController::class, 'run'])->name('admin.update.run');
        Route::post('update/backup', [AdminUpdateController::class, 'backup'])->name('admin.update.backup');
        Route::post('update/restore', [AdminUpdateController::class, 'restore'])->name('admin.update.restore');
        Route::get('update/backups/{name}', [AdminUpdateController::class, 'download'])->name('admin.update.download');
        Route::delete('update/backups/{stamp}', [AdminUpdateController::class, 'destroy'])->name('admin.update.backups.destroy');

        Route::get('reports', [AdminReportController::class, 'index'])->name('admin.reports');
        Route::get('reports/export', [AdminReportController::class, 'export'])->name('admin.reports.export');

        Route::get('guests', [AdminGuestController::class, 'index'])->name('admin.guests');
        Route::get('guests/export-consenting', [AdminGuestController::class, 'consenting'])->name('admin.guests.consenting');
        Route::get('guests/{guest}', [AdminGuestController::class, 'show'])->name('admin.guests.show');
        Route::post('guests/{guest}', [AdminGuestController::class, 'update'])->name('admin.guests.update');
        Route::get('guests/{guest}/export', [AdminGuestController::class, 'export'])->name('admin.guests.export');
        Route::post('guests/{guest}/erase', [AdminGuestController::class, 'erase'])->name('admin.guests.erase');

        Route::get('enquiries', [AdminEnquiryController::class, 'index'])->name('admin.enquiries');
        Route::get('enquiries/{enquiry}', [AdminEnquiryController::class, 'show'])->name('admin.enquiries.show');
        Route::post('enquiries/{enquiry}/reply', [AdminEnquiryController::class, 'reply'])->name('admin.enquiries.reply');
        Route::post('enquiries/{enquiry}/status', [AdminEnquiryController::class, 'status'])->name('admin.enquiries.status');
        Route::post('enquiries/{enquiry}/delete', [AdminEnquiryController::class, 'destroy'])->name('admin.enquiries.destroy');

        Route::get('bookings/{booking}/registration.pdf', [AdminBookingController::class, 'registration'])->name('admin.bookings.registration');
        Route::get('google-rates', [AdminGoogleRatesController::class, 'index'])->name('admin.google-rates');
        Route::get('google-rates/export', [AdminGoogleRatesController::class, 'export'])->name('admin.google-rates.export');

        Route::get('vouchers', [AdminVoucherController::class, 'index'])->name('admin.vouchers');
        Route::post('vouchers', [AdminVoucherController::class, 'store'])->name('admin.vouchers.store');
        Route::post('vouchers/instructions', [AdminVoucherController::class, 'instructions'])->name('admin.vouchers.instructions');
        Route::get('vouchers/{voucher}.pdf', [AdminVoucherController::class, 'download'])->name('admin.vouchers.download');
        Route::post('vouchers/{voucher}/activate', [AdminVoucherController::class, 'activate'])->name('admin.vouchers.activate');
        Route::post('vouchers/{voucher}/void', [AdminVoucherController::class, 'void'])->name('admin.vouchers.void');
        Route::post('vouchers/{voucher}/resend', [AdminVoucherController::class, 'resend'])->name('admin.vouchers.resend');

        Route::get('reviews', [AdminReviewController::class, 'index'])->name('admin.reviews');
        Route::post('reviews/{review}/publish', [AdminReviewController::class, 'publish'])->name('admin.reviews.publish');
        Route::post('reviews/{review}/unpublish', [AdminReviewController::class, 'unpublish'])->name('admin.reviews.unpublish');
        Route::post('reviews/{review}/respond', [AdminReviewController::class, 'respond'])->name('admin.reviews.respond');
        Route::post('reviews/{review}/delete', [AdminReviewController::class, 'destroy'])->name('admin.reviews.destroy');

        Route::get('housekeeping', [AdminHousekeepingController::class, 'index'])->name('admin.housekeeping');
        Route::post('housekeeping/{room}/clean', [AdminHousekeepingController::class, 'clean'])->name('admin.housekeeping.clean');
        Route::post('housekeeping/{room}/dirty', [AdminHousekeepingController::class, 'dirty'])->name('admin.housekeeping.dirty');

        Route::get('rooms', [AdminRoomController::class, 'index'])->name('admin.rooms');
        Route::post('rooms', [AdminRoomController::class, 'store'])->name('admin.rooms.store');
        Route::post('rooms/{room}', [AdminRoomController::class, 'update'])->name('admin.rooms.update');
        Route::post('rooms/{room}/delete', [AdminRoomController::class, 'destroy'])->name('admin.rooms.destroy');

        Route::get('bookings', [AdminBookingController::class, 'index'])->name('admin.bookings.index');
        Route::get('bookings/create', [AdminBookingController::class, 'create'])->name('admin.bookings.create');
        Route::post('bookings', [AdminBookingController::class, 'store'])->name('admin.bookings.store');
        Route::get('bookings/{booking}/edit', [AdminBookingController::class, 'edit'])->name('admin.bookings.edit');
        Route::put('bookings/{booking}', [AdminBookingController::class, 'update'])->name('admin.bookings.update');
        Route::post('bookings/{booking}/payments', [AdminBookingController::class, 'recordPayment'])->name('admin.bookings.payments');
        Route::post('bookings/{booking}/payments/{payment}/refund', [AdminBookingController::class, 'refund'])->name('admin.bookings.refund');
        Route::post('bookings/{booking}/confirm', [AdminBookingController::class, 'confirm'])->name('admin.bookings.confirm');
        Route::post('bookings/{booking}/cancel', [AdminBookingController::class, 'cancel'])->name('admin.bookings.cancel');
        Route::post('bookings/{booking}/no-show', [AdminBookingController::class, 'noShow'])->name('admin.bookings.no-show');

        Route::get('front-desk', [AdminFrontDeskController::class, 'index'])->name('admin.front-desk');
        Route::post('front-desk/{booking}/check-in', [AdminFrontDeskController::class, 'checkIn'])->name('admin.front-desk.check-in');
        Route::post('front-desk/{booking}/check-out', [AdminFrontDeskController::class, 'checkOut'])->name('admin.front-desk.check-out');
        Route::post('front-desk/{booking}/departure-time', [AdminFrontDeskController::class, 'departureTime'])->name('admin.front-desk.departure-time');
        Route::post('front-desk/{booking}/assign-room', [AdminFrontDeskController::class, 'assignRoom'])->name('admin.front-desk.assign-room');

        Route::get('venues', [AdminVenueController::class, 'index'])->name('admin.venues');
        Route::get('venues/create', [AdminVenueController::class, 'create'])->name('admin.venues.create');
        Route::post('venues', [AdminVenueController::class, 'store'])->name('admin.venues.store');
        Route::get('venues/{venue}/edit', [AdminVenueController::class, 'edit'])->name('admin.venues.edit');
        Route::put('venues/{venue}', [AdminVenueController::class, 'update'])->name('admin.venues.update');
        Route::delete('venues/{venue}', [AdminVenueController::class, 'destroy'])->name('admin.venues.destroy');
        Route::post('venues/{venue}/sections', [AdminVenueController::class, 'storeSection'])->name('admin.venues.sections.store');
        Route::delete('venues/{venue}/sections/{section}', [AdminVenueController::class, 'destroySection'])->name('admin.venues.sections.destroy');
        Route::post('venues/{venue}/dishes', [AdminVenueController::class, 'saveDishes'])->name('admin.venues.dishes');

        Route::get('promo-codes', [AdminPromoCodeController::class, 'index'])->name('admin.promo-codes');
        Route::get('promo-codes/create', [AdminPromoCodeController::class, 'create'])->name('admin.promo-codes.create');
        Route::post('promo-codes', [AdminPromoCodeController::class, 'store'])->name('admin.promo-codes.store');
        Route::get('promo-codes/{promoCode}/edit', [AdminPromoCodeController::class, 'edit'])->name('admin.promo-codes.edit');
        Route::put('promo-codes/{promoCode}', [AdminPromoCodeController::class, 'update'])->name('admin.promo-codes.update');
        Route::delete('promo-codes/{promoCode}', [AdminPromoCodeController::class, 'destroy'])->name('admin.promo-codes.destroy');

        Route::get('channels', [AdminChannelController::class, 'index'])->name('admin.channels');
        Route::get('channels/create', [AdminChannelController::class, 'create'])->name('admin.channels.create');
        Route::post('channels', [AdminChannelController::class, 'store'])->name('admin.channels.store');
        Route::get('channels/{feed}/edit', [AdminChannelController::class, 'edit'])->name('admin.channels.edit');
        Route::put('channels/{feed}', [AdminChannelController::class, 'update'])->name('admin.channels.update');
        Route::delete('channels/{feed}', [AdminChannelController::class, 'destroy'])->name('admin.channels.destroy');
        Route::post('channels/{feed}/sync', [AdminChannelController::class, 'sync'])->name('admin.channels.sync');
        Route::post('channels/review/{channelBooking}', [AdminChannelController::class, 'resolve'])->name('admin.channels.resolve');

        Route::get('invoices', [AdminInvoiceController::class, 'index'])->name('admin.invoices');
        Route::get('invoices/export', [AdminInvoiceController::class, 'export'])->name('admin.invoices.export');
        Route::get('invoices/{invoice}.pdf', [AdminInvoiceController::class, 'download'])->name('admin.invoices.download');

        Route::get('room-types', [AdminRoomTypeController::class, 'index'])->name('admin.room-types');
        Route::get('room-types/create', [AdminRoomTypeController::class, 'create'])->name('admin.room-types.create');
        Route::post('room-types', [AdminRoomTypeController::class, 'store'])->name('admin.room-types.store');
        Route::get('room-types/{roomType}/edit', [AdminRoomTypeController::class, 'edit'])->name('admin.room-types.edit');
        Route::put('room-types/{roomType}', [AdminRoomTypeController::class, 'update'])->name('admin.room-types.update');

        Route::get('rate-plans', [AdminRatePlanController::class, 'index'])->name('admin.rate-plans');
        Route::get('rate-plans/create', [AdminRatePlanController::class, 'create'])->name('admin.rate-plans.create');
        Route::post('rate-plans', [AdminRatePlanController::class, 'store'])->name('admin.rate-plans.store');
        Route::get('rate-plans/{ratePlan}/edit', [AdminRatePlanController::class, 'edit'])->name('admin.rate-plans.edit');
        Route::put('rate-plans/{ratePlan}', [AdminRatePlanController::class, 'update'])->name('admin.rate-plans.update');
        Route::delete('rate-plans/{ratePlan}', [AdminRatePlanController::class, 'destroy'])->name('admin.rate-plans.destroy');

        Route::get('seasons', [AdminSeasonController::class, 'index'])->name('admin.seasons');
        Route::post('seasons', [AdminSeasonController::class, 'store'])->name('admin.seasons.store');
        Route::get('seasons/{season}/edit', [AdminSeasonController::class, 'edit'])->name('admin.seasons.edit');
        Route::put('seasons/{season}', [AdminSeasonController::class, 'update'])->name('admin.seasons.update');
        Route::delete('seasons/{season}', [AdminSeasonController::class, 'destroy'])->name('admin.seasons.destroy');

        Route::get('extras', [AdminExtraController::class, 'index'])->name('admin.extras');
        Route::get('extras/create', [AdminExtraController::class, 'create'])->name('admin.extras.create');
        Route::post('extras', [AdminExtraController::class, 'store'])->name('admin.extras.store');
        Route::get('extras/{extra}/edit', [AdminExtraController::class, 'edit'])->name('admin.extras.edit');
        Route::put('extras/{extra}', [AdminExtraController::class, 'update'])->name('admin.extras.update');
        Route::delete('extras/{extra}', [AdminExtraController::class, 'destroy'])->name('admin.extras.destroy');

        Route::get('photos', [PhotoController::class, 'index'])->name('admin.photos');
        Route::get('photos/{subject}', [PhotoController::class, 'show'])->name('admin.photos.show');
        Route::post('photos/{subject}', [PhotoController::class, 'store'])->name('admin.photos.store');
        Route::put('photos/{subject}/{media}', [PhotoController::class, 'update'])->name('admin.photos.update');
        Route::delete('photos/{subject}/{media}', [PhotoController::class, 'destroy'])->name('admin.photos.destroy');
    });
});

/*
| The bare domain, when every locale is prefixed. Content-negotiated and a
| 302, never a 301: the target depends on Accept-Language, and a permanent
| redirect would be cached by the first visitor's browser and then served to
| that visitor in that language forever.
*/
if (Localization::prefix(Localization::defaultLocale()) !== '') {
    Route::get('/', static function (Request $request) {
        $locale = $request->getPreferredLanguage(Localization::locales());

        return redirect(
            Localization::route('home', [], Localization::isSupported($locale) ? $locale : null),
            302
        );
    })->name('root');
}

$locales = Localization::locales();

usort($locales, static fn (string $a, string $b): int => (Localization::prefix($a) === '' ? 1 : 0)
    <=> (Localization::prefix($b) === '' ? 1 : 0));

foreach ($locales as $locale) {
    Route::prefix(Localization::prefix($locale))
        ->name($locale.'.')
        ->middleware(SetLocale::class.':'.$locale)
        ->group(function () use ($locale): void {
            Route::get('/', HomeController::class)->name('home');

            $rooms = Localization::segment('rooms', $locale);

            Route::get($rooms, [RoomTypeController::class, 'index'])->name('rooms.index');
            Route::get($rooms.'/{slug}', [RoomTypeController::class, 'show'])->name('rooms.show');

            $dining = Localization::segment('dining', $locale);

            Route::get($dining, [VenueController::class, 'index'])->name('venues.index');
            Route::get($dining.'/{slug}', [VenueController::class, 'show'])->name('venues.show');

            $events = Localization::segment('events', $locale);

            Route::get($events, [EventController::class, 'index'])->name('events.index');
            Route::get($events.'/{slug}', [EventController::class, 'show'])->name('events.show');

            $booking = Localization::segment('booking', $locale);

            Route::get($booking.'/search', [BookingController::class, 'search'])->name('booking.search');
            Route::get($booking.'/checkout', [BookingController::class, 'checkout'])->name('booking.checkout');
            Route::post($booking, [BookingController::class, 'store'])
                ->middleware('throttle:booking')
                ->name('booking.store');
            // Both carry the manage token: a reference is a counter, and a
            // page keyed on a counter is every guest's booking to anyone
            // who can add one.
            Route::get($booking.'/pay/{reference}/{token}', [BookingController::class, 'pay'])->name('booking.pay');
            Route::get($booking.'/confirmation/{reference}/{token}', [BookingController::class, 'confirmation'])->name('booking.confirmation');
            Route::get($booking.'/manage/{reference}/{token}', [BookingController::class, 'manage'])->name('booking.manage');
            Route::get($booking.'/manage/{reference}/{token}/credit-note.pdf', [BookingController::class, 'creditNote'])
                ->name('booking.credit-note');
            Route::get($booking.'/manage/{reference}/{token}/invoice.pdf', [BookingController::class, 'invoice'])
                ->name('booking.invoice');
            // Settling the balance online (§8): POST creates the intent,
            // GET only renders it — a crawler must not mint intents.
            Route::get($booking.'/manage/{reference}/{token}/balance', [BookingController::class, 'payBalance'])
                ->name('booking.balance');
            Route::post($booking.'/manage/{reference}/{token}/balance', [BookingController::class, 'startBalancePayment'])
                ->middleware('throttle:booking')
                ->name('booking.pay-balance');
            // A review can only come through the manage token, which is
            // the whole point: every review belongs to a stay that
            // happened (§5, FEATURE_REVIEWS).
            Route::post($booking.'/manage/{reference}/{token}/review', [BookingController::class, 'storeReview'])
                ->middleware('throttle:booking')
                ->name('booking.review');
            // Online check-in (§12): the registration form, before arrival.
            Route::get($booking.'/manage/{reference}/{token}/check-in', [BookingController::class, 'checkIn'])->name('booking.checkin');
            Route::post($booking.'/manage/{reference}/{token}/check-in', [BookingController::class, 'storeCheckIn'])
                ->middleware('throttle:booking')
                ->name('booking.checkin.store');
            // Paying with a gift voucher (§8): throttled hard, because a
            // voucher code is a bearer instrument and this is where one
            // would be guessed.
            Route::post($booking.'/manage/{reference}/{token}/voucher', [BookingController::class, 'redeemVoucher'])
                ->middleware('throttle:6,1')
                ->name('booking.voucher');
            Route::post($booking.'/manage/{reference}/{token}/late-checkout', [BookingController::class, 'requestLateCheckout'])
                ->middleware('throttle:booking')
                ->name('booking.late-checkout');
            Route::post($booking.'/manage/{reference}/{token}/cancel', [BookingController::class, 'cancel'])
                ->middleware('throttle:booking')
                ->name('booking.cancel');

            // Gift vouchers (§8). Registered always, so the URLs exist for
            // Localization::route(); the controller 404s while the feature
            // is off, which is what an install that does not sell them
            // should look like.
            $vouchers = Localization::segment('vouchers', $locale);
            Route::get($vouchers, [VoucherController::class, 'show'])->name('vouchers');
            Route::post($vouchers, [VoucherController::class, 'store'])
                ->middleware('throttle:contact')
                ->name('vouchers.store');

            $contact = Localization::segment('contact', $locale);

            Route::get($contact, [ContactController::class, 'show'])->name('contact');
            Route::post($contact, [ContactController::class, 'submit'])
                ->middleware('throttle:contact')
                ->name('contact.submit');

            // CMS pages last: {slug} would otherwise swallow "rooms".
            Route::get('{slug}', [PageController::class, 'show'])
                ->where('slug', '(?!'.implode('|', Localization::RESERVED).')[a-z0-9\-]+')
                ->name('page');
        });
}

/*
| With DOBA_HIDE_DEFAULT_PREFIX on, the default locale is served without a
| prefix — so /en/rooms and /rooms would both exist. Permanently redirect
| the prefixed form rather than serving it: duplicate content is exactly
| what the canonical tags elsewhere are there to prevent.
*/
if (Localization::prefix($default = Localization::defaultLocale()) === '') {
    Route::get($default.'/{path?}', static fn (?string $path = null) => redirect(
        '/'.ltrim((string) $path, '/'), 301
    ))->where('path', '.*');
}
