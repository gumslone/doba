<?php

declare(strict_types=1);

use App\Http\Middleware\CaptureReferral;
use App\Http\Middleware\DrainQueueAfterResponse;
use App\Http\Middleware\EnsureInstalled;
use App\Http\Middleware\RunSchedulerWhenIdle;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\StaffAccess;
use App\Models\Redirect;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            // Outside both groups: see routes/directory.php for why.
            require __DIR__.'/../routes/directory.php';
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // SetLocale is applied per locale route group with the locale as a
        // parameter (see routes/web.php), not globally: routes outside a
        // group — sitemap.xml, robots.txt, /up, webhooks — have no locale to
        // negotiate and address every locale explicitly instead.
        //
        // Which proxies are believed is config/trustedproxy.php, read by
        // the framework's own middleware — deliberately not "*" here: that
        // let any visitor choose their own IP address, and with it step
        // around every rate limit. https in generated URLs does not depend
        // on it; AppServiceProvider forces the scheme from APP_URL.

        $middleware->redirectGuestsTo('/admin/login');
        // The screen a hotel opens in the morning, not the CMS — or, for
        // somebody whose role stops short of it, whichever is theirs.
        $middleware->redirectUsersTo('/admin');

        // A role is checked before the route's models are looked up. The
        // other way round, a receptionist posting to a refund they may
        // not make would learn from a 404 which payments exist.
        $middleware->prependToPriorityList(SubstituteBindings::class, StaffAccess::class);

        // Webhooks authenticate by provider signature, not by session.
        $middleware->validateCsrfTokens(except: ['webhooks/*']);

        // §14 response headers on every route — web, api and webhooks alike.
        $middleware->append(SecurityHeaders::class);

        // Only on the site a guest browses: an aggregator's `?ref=` has to
        // survive them changing their dates twice before they book (§21).
        $middleware->web(append: CaptureReferral::class);

        // The scheduler for a host with no cron: runs after the response,
        // and only when nothing else has run it for a few minutes (§15).
        $middleware->web(append: RunSchedulerWhenIdle::class);

        // The queue worker for a host with no worker: the request that
        // queued a mail sends it once the response has gone (§15). Global,
        // because payment webhooks and the API queue mail too.
        $middleware->append(DrainQueueAfterResponse::class);

        // Prepended, so an uninstalled copy answers the wizard rather than
        // whatever a half-configured route would have done — and so an
        // installed one 404s /install before anything else looks at it.
        $middleware->prepend(EnsureInstalled::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        /*
         * Legacy-URL redirects, checked only on a 404.
         *
         * Doing this in middleware would mean a redirects query on every
         * request forever, to serve a table that is empty on most installs
         * and only ever consulted for URLs from a site that no longer
         * exists. A 404 is exactly the moment the question becomes relevant.
         */
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if (! Schema::hasTable('redirects')) {
                return null;
            }

            $from = Redirect::normalise($request->path());

            $redirect = Redirect::query()
                ->where('from', $from)
                ->where('is_active', true)
                ->first();

            if ($redirect === null) {
                return null;
            }

            $redirect->increment('hits');

            $target = str_starts_with($redirect->to, 'http')
                ? $redirect->to
                : url($redirect->to);

            // Carry the query string across: an old campaign URL keeps its
            // UTM parameters, so the migration does not blank out the
            // attribution the hotel is paying to measure.
            if (($query = $request->getQueryString()) !== null) {
                $target .= (str_contains($target, '?') ? '&' : '?').$query;
            }

            return redirect()->away($target, $redirect->code);
        });
    })->create();
