<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\StaffInvite;
use App\Models\User;
use App\Support\Demo\Demo;
use App\Support\Security\Access;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Throwable;

/**
 * Two ways to a first or a new password (§14): the link a forgetful
 * person asks for, and the link an owner sends to a new member of staff.
 *
 * Neither one is a login. A new password still meets the second factor
 * at the door, where the account has one: a mailbox somebody else can
 * read must not be worth more than the password it replaces.
 */
class PasswordResetController extends Controller
{
    public function request(): View
    {
        $this->offered();

        return view('admin.forgot');
    }

    /**
     * Always the same answer, whether or not the address has an account:
     * this form must not be a way to find out who works here.
     */
    public function send(Request $request): RedirectResponse
    {
        $this->offered();

        $validated = $request->validate(['email' => ['required', 'email']]);

        $user = User::query()->where('email', $validated['email'])->first();

        // The demo's one account is everybody's; nobody resets it.
        if ($user !== null && $user->disabled_at === null && ! Demo::enabled()) {
            try {
                // The broker throttles per address on its own (one a minute).
                Password::broker()->sendResetLink(['email' => $user->email]);
            } catch (Throwable $e) {
                // A mail server that is down is the owner's problem to
                // read about in the log, not this visitor's to be told.
                report($e);
            }
        }

        return redirect('/admin/login')->with('status', __('admin.reset_sent'));
    }

    public function edit(Request $request, string $token): View
    {
        $this->offered();

        return view('admin.reset', [
            'heading' => __('admin.reset_title'),
            'action' => '/admin/reset',
            'token' => $token,
            'email' => (string) $request->query('email', ''),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $this->offered();

        $validated = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'confirmed', PasswordRule::min(12)],
        ]);

        $status = Password::broker()->reset(
            $validated,
            function (User $user, string $password): void {
                $user->forceFill([
                    'password' => Hash::make($password),
                    // Every remembered browser is forgotten with the old password.
                    'remember_token' => Str::random(60),
                ])->save();
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            return back()->withInput($request->only('email'))->withErrors(['email' => __('admin.reset_invalid')]);
        }

        // Whoever locked the account by guessing has not locked out its owner.
        RateLimiter::clear('admin-login:'.sha1(mb_strtolower($validated['email'])));

        return redirect('/admin/login')->with('status', __('admin.reset_done'));
    }

    /**
     * The invitation. The signature says the link is ours and not yet
     * expired; `invited_at` says it has not been used.
     */
    public function invitation(User $user): View
    {
        abort_unless($this->waiting($user), 410);

        return view('admin.reset', [
            'heading' => __('admin.invite_title'),
            'intro' => __('admin.invite_intro', ['email' => $user->email, 'role' => $user->role->label()]),
            'action' => request()->getRequestUri(),
            'token' => null,
            'email' => $user->email,
        ]);
    }

    public function accept(Request $request, User $user): RedirectResponse
    {
        abort_unless($this->waiting($user), 410);

        $validated = $request->validate([
            'password' => ['required', 'confirmed', PasswordRule::min(12)],
        ]);

        $user->forceFill([
            'password' => Hash::make($validated['password']),
            'invited_at' => null,
            // They read the mail to get here.
            'email_verified_at' => now(),
            'remember_token' => Str::random(60),
        ])->save();

        Auth::login($user);
        $request->session()->regenerate();

        return redirect(Access::home($user))->with('saved', __('admin.invite_accepted'));
    }

    /**
     * A hotel may switch the mailed reset off (config doba.admin). Then
     * these screens do not exist; invitations are unaffected.
     */
    private function offered(): void
    {
        abort_unless((bool) config('doba.admin.password_reset', true), 404);
    }

    private function waiting(User $user): bool
    {
        return $user->invited_at !== null
            && $user->disabled_at === null
            // A link re-sent replaces the one before it in practice: the
            // older one has simply been waiting longer than it may.
            && $user->invited_at->addHours(StaffInvite::HOURS)->isFuture();
    }
}
