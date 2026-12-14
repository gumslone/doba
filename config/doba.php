<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Doba — the per-hotel switchboard
|--------------------------------------------------------------------------
|
| This file is byte-identical across every install. Everything that varies
| per hotel lives in .env, in the database (settings + content), or in an
| optional theme directory. Anything a hotelier should be able to change
| themselves belongs in the database and is edited in the admin panel —
| .env and this file hold only what a developer sets at install time.
|
*/

return [

    'theme' => env('DOBA_THEME', 'default'),

    'currency' => env('DOBA_CURRENCY', 'EUR'),

    // The hotel's timezone: business dates, stored timestamps and every
    // time shown to a person. config/app.php applies the same value to
    // the whole process, so no two parts of the system can disagree.
    //
    // The wizard and the settings screen wrote their choice to
    // APP_TIMEZONE for a long time, which nothing read — so that value,
    // where a hotelier set one, is honoured first. They write both now.
    'timezone' => (static function (): string {
        $chosen = env('APP_TIMEZONE');

        return is_string($chosen) && $chosen !== '' && $chosen !== 'UTC'
            ? $chosen
            : (string) env('DOBA_TIMEZONE', 'Europe/Berlin');
    })(),

    /*
    |--------------------------------------------------------------------------
    | Locales
    |--------------------------------------------------------------------------
    |
    | The first entry is the default locale. When 'hide_default_prefix' is true
    | the default locale is served without a URL prefix (/rooms instead of
    | /en/rooms) and the prefixed variant permanently redirects to it, so a
    | page never exists at two URLs.
    |
    */

    'locales' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('DOBA_LOCALES', 'en,de,fr,nl'))
    ))),

    'hide_default_prefix' => (bool) env('DOBA_HIDE_DEFAULT_PREFIX', false),

    'checkin_from' => env('DOBA_CHECKIN_FROM', '15:00'),

    'checkout_until' => env('DOBA_CHECKOUT_UNTIL', '11:00'),

    'features' => [
        'online_payment' => (bool) env('FEATURE_PAYMENT', true),
        'deposit_only' => (bool) env('FEATURE_DEPOSIT_ONLY', true),
        'ota_sync' => (bool) env('FEATURE_OTA_SYNC', false),
        'promo_codes' => (bool) env('FEATURE_PROMO', true),
        'extras' => (bool) env('FEATURE_EXTRAS', true),
        'reviews' => (bool) env('FEATURE_REVIEWS', false),
        // Sold on the website, paid to the hotel directly, activated in the
        // admin. Off until the hotel has written its payment instructions.
        'vouchers' => (bool) env('FEATURE_VOUCHERS', false),
        // The registration form, filled in before arrival from the guest's
        // booking page; the desk prints it for the signature.
        'online_checkin' => (bool) env('FEATURE_ONLINE_CHECKIN', false),
        'multi_property' => false, // always false in this model
    ],

    /*
    |--------------------------------------------------------------------------
    | Payments
    |--------------------------------------------------------------------------
    |
    | The default gateway the checkout initiates with; provider credentials
    | live in config/services.php. Webhook endpoints stay active for every
    | configured provider regardless of this default, because switching
    | gateways must not orphan events for payments made under the old one.
    |
    */

    'payment' => [
        // What is collected at booking when FEATURE_DEPOSIT_ONLY is on,
        // in basis points of the room price — 10000 is the whole room
        // price, 3000 is 30%. With FEATURE_DEPOSIT_ONLY off, the whole
        // booking (extras and city tax included) is due at booking and
        // this is ignored. City tax never sits in a deposit either way:
        // the deposit secures the room, the tax is settled with the stay.
        'deposit_bps' => (int) env('DOBA_DEPOSIT_BPS', 10000),
        'gateway' => env('PAYMENT_GATEWAY', 'manual'), // stripe | paypal | liqpay | coinbase | manual
    ],

    /*
    |--------------------------------------------------------------------------
    | Seeded admin account
    |--------------------------------------------------------------------------
    |
    | Used only by the database seeder for the demo /admin login. Override
    | both before seeding any install reachable from the internet; the
    | installation wizard (§16) replaces this with a real owner-account step.
    |
    */

    'admin' => [
        'email' => env('DOBA_ADMIN_EMAIL', 'admin@example.com'),
        'password' => env('DOBA_ADMIN_PASSWORD', 'password'),
        // Switched off at runtime by the install wizard: demo content in
        // a real hotel must not come with a login the README prints.
        'seed' => true,
        // "Forgot your password?" on the login screen. On by default,
        // because most hotels have no shell to run the reset command in.
        // It makes the mailbox a way into the account (never past the
        // second factor); a hotel that would rather it were not can
        // switch it off and keep `doba:admin:reset-password` as the only
        // way back.
        'password_reset' => (bool) env('DOBA_ADMIN_PASSWORD_RESET', true),
    ],

    'booking' => [
        'hold_minutes' => (int) env('DOBA_HOLD_MINUTES', 20),
        // A booking the desk takes "on hold" for a caller who will ring
        // back keeps its room this long before it is released.
        'desk_hold_hours' => (int) env('DOBA_DESK_HOLD_HOURS', 24),
        'max_nights' => (int) env('DOBA_MAX_NIGHTS', 30),
        'booking_window_days' => (int) env('DOBA_BOOKING_WINDOW_DAYS', 540),
        'cancellation_policy' => env('DOBA_CANCELLATION_POLICY', 'flexible'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Lifecycle mail (§13)
    |--------------------------------------------------------------------------
    |
    | The two messages a good front desk sends by hand and a tired one
    | forgets: "we are looking forward to you" a few days out — carrying
    | the balance still owed and a link to settle it — and a thank-you
    | the morning after departure. Both are sent by doba:guest-mail on
    | the scheduler, both stamp the booking so a rerun cannot repeat
    | them, and neither sends while outgoing mail is unconfirmed.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Returning-guest discount (§7, phase 7)
    |--------------------------------------------------------------------------
    |
    | The loyalty scheme a small hotel can actually run: no points, no
    | tiers, no card. A guest who has stayed before and books direct again
    | with the same email gets a percentage off, automatically, and the
    | invoice says so. Basis points, like every other rate here — 500 is
    | 5%. `min_stays` is completed stays before this one; 1 means any
    | returning guest.
    |
    | Applied only to bookings made on the hotel's own site, never to a
    | channel manager's, and never on top of a promo code: a guest who
    | typed a code chose that offer.
    |
    */

    'loyalty' => [
        'discount_bps' => (int) env('DOBA_LOYALTY_DISCOUNT_BPS', 0),
        'min_stays' => (int) env('DOBA_LOYALTY_MIN_STAYS', 1),
    ],

    /*
    |--------------------------------------------------------------------------
    | City tax (§7)
    |--------------------------------------------------------------------------
    |
    | Per person, per night, in minor units — the Kurtaxe/Ortstaxe/taxe de
    | séjour most European municipalities levy and require SHOWN
    | SEPARATELY on the invoice. It is outside VAT and outside the room
    | price: it never appears in a nightly rate, an ARI push or a
    | directory quote, because those price the room and this taxes the
    | person.
    |
    | Children are exempt by default, which matches most municipal rules;
    | a municipality that taxes every age sets the flag to false.
    |
    */

    'taxes' => [
        'city_tax_per_person_night' => (int) env('DOBA_CITY_TAX', 0),
        'city_tax_children_exempt' => (bool) env('DOBA_CITY_TAX_CHILDREN_EXEMPT', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Privacy retention (§14)
    |--------------------------------------------------------------------------
    |
    | Months after a guest's last checkout before their profile is
    | anonymised unasked. Data protection law expects data to go when its
    | purpose has, not when somebody remembers to write in. Invoices and
    | booking amounts stay — tax law keeps the books regardless of who
    | asks. 0 switches the clock off.
    |
    */

    'privacy' => [
        'retention_months' => (int) env('DOBA_RETENTION_MONTHS', 24),
    ],

    'guest_mail' => [
        // Days before arrival. 0 switches the pre-arrival mail off.
        'pre_arrival_days' => (int) env('DOBA_MAIL_PRE_ARRIVAL_DAYS', 3),
        'post_stay' => (bool) env('DOBA_MAIL_POST_STAY', true),
        // A reminder to a guest whose unfinished booking expired. OFF by
        // default: in several countries that is advertising and needs
        // consent. A hotel switches it on knowing its own law.
        'recovery' => (bool) env('DOBA_MAIL_RECOVERY', false),
        'recovery_after_minutes' => (int) env('DOBA_MAIL_RECOVERY_AFTER', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | SEO
    |--------------------------------------------------------------------------
    |
    | Half the point of a direct-booking site: the hotel is paying this
    | platform to stop paying an OTA 15–18% commission, which only works if
    | the site ranks and converts. These are the knobs; the implementation
    | lives in App\Support\Seo.
    |
    */

    'seo' => [
        // Emit <meta name="robots" content="noindex"> across the whole site.
        // Staging installs set DOBA_NOINDEX=true so demo.<domain> never ranks.
        'noindex' => (bool) env('DOBA_NOINDEX', false),

        // Appended to every <title> that does not opt out.
        'title_separator' => env('DOBA_TITLE_SEPARATOR', ' · '),

        // Truncation budgets — Google renders roughly this much.
        'title_max' => 60,
        'description_max' => 160,

        // Widths generated for responsive images (srcset), in CSS pixels.
        'image_widths' => [480, 768, 1024, 1440, 1920],

        // Fallback social sharing image, relative to the public disk.
        'og_image' => env('DOBA_OG_IMAGE'),

        'twitter_site' => env('DOBA_TWITTER_SITE'),

        // Written into robots.txt and the sitemap index.
        'sitemap_path' => 'sitemap.xml',
    ],

    /*
    |--------------------------------------------------------------------------
    | Structured data
    |--------------------------------------------------------------------------
    |
    | schema.org type for the property. Hotel is right for most; the plan's
    | §20 open question about spa/sanatorium properties is what would change
    | this to Resort or MedicalClinic.
    |
    */

    'schema' => [
        'type' => env('DOBA_SCHEMA_TYPE', 'Hotel'),
        'price_range' => env('DOBA_PRICE_RANGE', '€€'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Security headers
    |--------------------------------------------------------------------------
    |
    | HSTS is on wherever HTTPS is real, which is right for a hotel serving
    | its own domain. Turn it off where the install does NOT own the domain
    | it answers on — a preview or demo running under someone else's
    | wildcard host, where `includeSubDomains` would assert a year of
    | policy over a domain that is not yours to set it for.
    |
    */

    'security' => [
        'hsts' => (bool) env('DOBA_HSTS', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Backups
    |--------------------------------------------------------------------------
    |
    | A backup is the database AND the uploaded photos: restoring the
    | database alone gives a hotel back every booking and a website of
    | broken images. `keep` counts SETS, not files, so pruning can never
    | leave a snapshot whose photos have gone.
    |
    | The nightly run is on by default. A hotel that never once thought
    | about backups is exactly the hotel that needs them.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Installation markers
    |--------------------------------------------------------------------------
    |
    | Where the two "this copy is installed" markers live. The lock file
    | is configurable because `storage/` is ephemeral on some hosts — a
    | platform that rebuilds the container between deploys would otherwise
    | send a live hotel back to the install wizard.
    |
    */

    /*
    | Online check-in (§12).
    */
    'checkin' => [
        // Days before arrival the form opens.
        'open_days' => (int) env('DOBA_CHECKIN_OPEN_DAYS', 3),
        // Whose ID document is asked for: none | foreign | all. Registration
        // law differs by country — set what yours requires.
        'require_document' => env('DOBA_CHECKIN_DOCUMENT', 'foreign'),
        // "Foreign" is measured against this ISO country code.
        'home_country' => env('DOBA_CHECKIN_HOME_COUNTRY', 'DE'),
        // Show arrival instructions (a key-box code) only once the stay is paid.
        'instructions_require_paid' => (bool) env('DOBA_CHECKIN_INSTRUCTIONS_PAID', false),
        // Registration forms are destroyed this many days after departure.
        'retain_days' => (int) env('DOBA_CHECKIN_RETAIN_DAYS', 365),
    ],

    /*
    | Gift vouchers (§8). Amounts in minor units.
    */
    'vouchers' => [
        'amounts' => array_map(static fn (string $a): int => (int) round(((float) $a) * 100), array_filter(explode(',', (string) env('DOBA_VOUCHER_AMOUNTS', '50,100,150,250')))),
        'min' => (int) env('DOBA_VOUCHER_MIN', 2500),
        'max' => (int) env('DOBA_VOUCHER_MAX', 200000),
        // Valid to the end of the year, this many years on.
        'valid_years' => (int) env('DOBA_VOUCHER_VALID_YEARS', 3),
    ],

    /*
    | The public demo (§22). On, the install hands out its admin login on
    | every page, makes the dangerous half of the admin read-only, never
    | sends mail or takes a payment, and rebuilds itself nightly. It is
    | also the ONLY switch that lets doba:demo:reset drop the database.
    */
    'demo' => [
        'enabled' => (bool) env('DOBA_DEMO', false),
        'reset_at' => env('DOBA_DEMO_RESET_AT', '04:00'),
    ],

    /*
    | The scheduler (§15). A cron line is the right way to run it; where a
    | host offers none, visitor traffic runs it instead, after the response.
    */
    'scheduler' => [
        'web_fallback' => (bool) env('DOBA_WEB_CRON', true),
        // Seconds without a run before a visitor's request steps in.
        'stale_after' => (int) env('DOBA_WEB_CRON_AFTER', 180),
        'heartbeat_path' => env('DOBA_HEARTBEAT_PATH', storage_path('framework/scheduler-heartbeat.json')),
    ],

    /*
    | Mail and webhooks are queued. Where no worker runs — shared hosting —
    | the request that queued the work does it after the response, and the
    | scheduler picks up whatever is retried. Off only for an operator who
    | runs a real worker and wants nothing else touching the queue.
    */
    /*
    | The hotel's own copy of the news: a mail when a guest books or
    | cancels. Goes to the contact-page address unless another is named.
    */
    'notify' => [
        'bookings' => (bool) env('DOBA_NOTIFY_BOOKINGS', true),
        'email' => env('DOBA_NOTIFY_EMAIL'),
    ],

    'queue' => [
        'drain_after_response' => (bool) env('DOBA_QUEUE_DRAIN', true),
    ],

    'install' => [
        'lock_path' => env('DOBA_INSTALL_LOCK', storage_path('installed.lock')),
        'token_path' => env('DOBA_INSTALL_TOKEN', storage_path('install-token.txt')),
        // Where the wizard and the settings screen write environment
        // values. Only tests point this anywhere but the real .env.
        'env_path' => env('DOBA_ENV_PATH', base_path('.env')),
        // Where the wizard puts the SQLite file when the hotelier picks
        // SQLite. A container points this at its data volume; anywhere
        // else the framework's own database/ directory is right.
        'sqlite_path' => env('DOBA_SQLITE_PATH', database_path('database.sqlite')),
    ],

    'backups' => [
        'keep' => (int) env('DOBA_BACKUP_KEEP', 10),
        'uploads' => (bool) env('DOBA_BACKUP_UPLOADS', true),
        'nightly_at' => env('DOBA_BACKUP_AT', '03:15'),

        // A second copy, off this machine. Any configured filesystem
        // disk: 's3' out of the box, or a local disk whose root is a
        // mounted drive or an rclone/NFS path. Empty = local only, which
        // is a disk failure away from losing the hotel and its backups
        // together.
        'offsite_disk' => env('DOBA_BACKUP_OFFSITE_DISK'),
        'offsite_path' => env('DOBA_BACKUP_OFFSITE_PATH', 'doba-backups'),
        'offsite_keep' => (int) env('DOBA_BACKUP_OFFSITE_KEEP', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | Alerts (§15)
    |--------------------------------------------------------------------------
    |
    | Where "something broke" goes. Empty means the hotel's own contact
    | address — whoever reads the enquiries reads this. Nothing is sent
    | while outgoing mail is unconfirmed, and each problem is reported at
    | most once an hour.
    |
    */

    'alerts' => [
        'email' => env('DOBA_ALERT_EMAIL'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Directory listing (§21)
    |--------------------------------------------------------------------------
    |
    | Doba installs are separate hotels on separate domains with separate
    | databases, and that is the point. But a guest looking for "somewhere
    | in the Tyrol in September" has nowhere to look, because there is no
    | list of them — which is the one thing a group of independent hotels
    | loses by not being on a portal.
    |
    | So an install can publish a machine-readable description of itself
    | and let an aggregator find it. Two things make that safe:
    |
    |  - It is OFF until a hotelier turns it on. Listing a business
    |    without asking is not a default anyone gets to choose for them.
    |  - It publishes only what is already on the public website. No guest
    |    data, no bookings, no counts of how badly a month is selling.
    |
    | And the aggregator never takes the booking. It links into the
    | hotel's own funnel, which is the entire reason this software exists.
    |
    */

    'directory' => [
        'enabled' => (bool) env('DOBA_DIRECTORY', false),

        // Where to announce. A hotel can point this at a regional or
        // association-run hub instead; nothing here assumes one operator.
        'hub' => env('DOBA_DIRECTORY_HUB', 'https://directory.doba.dev'),

        // How many nights of live quoting an aggregator may ask for at
        // once, and how far ahead. A bounded answer beats a timeout.
        'max_nights' => (int) env('DOBA_DIRECTORY_MAX_NIGHTS', 30),
    ],

];
