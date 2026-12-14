<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\Security\Access;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * The one place a role is enforced (§14): every admin request, by the
 * name of the route it matched.
 *
 * Also where a switched-off account stops working. Checking that only at
 * the login would leave the person who was just let go with a session
 * that is good until its cookie expires.
 */
class StaffAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->disabled_at !== null) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect('/admin/login');
        }

        if (Access::allows($user, $request->route()?->getName())) {
            return $next($request);
        }

        // A page somebody may not open is a wrong turn, and they are sent
        // back to their own screen with a sentence. Anything else is a
        // form that should never have been posted, and gets no courtesy.
        abort_unless($request->isMethod('GET'), 403);

        return redirect(Access::home($user))->withErrors(['access' => __('admin.access_denied')]);
    }
}
