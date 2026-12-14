<?php

declare(strict_types=1);

namespace App\Support\Security;

use App\Models\User;

/**
 * Which part of the panel a route belongs to, and so who may use it.
 *
 * Decided here, by route name, and enforced by one middleware on the
 * whole admin group — not by a check in each controller, which is a
 * check somebody forgets in the controller that matters. A route that is
 * in no list falls to `system`, the owner's: a new screen is closed to
 * staff until somebody decides it is theirs, and a test fails until they
 * do.
 *
 *  - self          the account's own password, second factor, language
 *  - housekeeping  the list of doors to clean
 *  - desk          arrivals, bookings, payments taken, guests, enquiries
 *  - manage        prices, rooms, content, refunds, reports, guest data
 *  - system        settings, mail, API keys, updates, staff
 */
final class Access
{
    /**
     * First match wins, so the exceptions stand above the section they
     * are cut out of.
     *
     * @var array<string,string>
     */
    private const AREAS = [
        'admin.home' => 'self',
        'admin.logout' => 'self',
        'admin.security' => 'self',

        // Money going out, and the guest book leaving the building.
        'admin.bookings.refund' => 'manage',
        'admin.guests.erase' => 'manage',
        'admin.guests.export' => 'manage',
        'admin.guests.consenting' => 'manage',

        'admin.housekeeping' => 'housekeeping',

        'admin.front-desk' => 'desk',
        'admin.bookings' => 'desk',
        'admin.guests' => 'desk',
        'admin.enquiries' => 'desk',

        'admin.rooms' => 'manage',
        'admin.reviews' => 'manage',
        'admin.availability' => 'manage',
        'admin.invoices' => 'manage',
        'admin.reports' => 'manage',
        'admin.room-types' => 'manage',
        'admin.rate-plans' => 'manage',
        'admin.seasons' => 'manage',
        'admin.extras' => 'manage',
        'admin.promo-codes' => 'manage',
        'admin.vouchers' => 'manage',
        'admin.channels' => 'manage',
        'admin.google-rates' => 'manage',
        'admin.pages' => 'manage',
        'admin.events' => 'manage',
        'admin.venues' => 'manage',
        'admin.photos' => 'manage',
        'admin.styles' => 'manage',

        'admin.settings' => 'system',
        'admin.mail' => 'system',
        'admin.api' => 'system',
        'admin.update' => 'system',
        'admin.directory' => 'system',
        'admin.staff' => 'system',
    ];

    /** Where each role lands, in the order it is tried. */
    private const HOMES = [
        'desk' => '/admin/front-desk',
        'housekeeping' => '/admin/housekeeping',
    ];

    /**
     * The area a named route belongs to, or null when nobody has said.
     */
    public static function classify(?string $route): ?string
    {
        if ($route === null) {
            return null;
        }

        foreach (self::AREAS as $prefix => $area) {
            if ($route === $prefix || str_starts_with($route, $prefix.'.')) {
                return $area;
            }
        }

        return null;
    }

    public static function allows(User $user, ?string $route): bool
    {
        return $user->role->may(self::classify($route) ?? 'system');
    }

    /**
     * For the navigation: may this person open /admin/<section>?
     */
    public static function allowsPath(User $user, string $path): bool
    {
        $section = explode('/', trim((string) preg_replace('#^/?admin/?#', '', $path), '/'))[0];

        return self::allows($user, 'admin.'.$section);
    }

    /**
     * The first screen this person can actually use.
     */
    public static function home(User $user): string
    {
        foreach (self::HOMES as $area => $path) {
            if ($user->role->may($area)) {
                return $path;
            }
        }

        return '/admin/security';
    }
}
