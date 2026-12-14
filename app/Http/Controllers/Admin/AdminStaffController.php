<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Mail\StaffInvite;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Who works here, and as what (§14). The owner's screen.
 *
 * An owner cannot change or switch off their own account from it. That
 * one rule is what keeps a hotel from ending up with no owner at all:
 * whoever is acting is an owner, and stays one.
 */
class AdminStaffController extends Controller
{
    public function index(): View
    {
        return view('admin.staff.index', [
            'staff' => User::query()->orderByRaw('disabled_at is not null')->orderBy('name')->get(),
            'roles' => Role::cases(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:190', Rule::unique('users', 'email')],
            'role' => ['required', Rule::enum(Role::class)],
        ]);

        $user = new User(['name' => $validated['name'], 'email' => $validated['email']]);
        $user->forceFill([
            // Nobody knows this one, and nobody needs to: the invitation
            // replaces it.
            'password' => Hash::make(Str::random(64)),
            'role' => $validated['role'],
            'invited_at' => now(),
            'locale' => $request->user()?->locale,
        ])->save();

        return redirect('/admin/staff')->with('saved', $this->invite($user));
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $this->notOneself($request, $user);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'role' => ['required', Rule::enum(Role::class)],
        ]);

        $user->forceFill(['name' => $validated['name'], 'role' => $validated['role']])->save();

        return redirect('/admin/staff')->with('saved', __('admin.saved'));
    }

    public function disable(Request $request, User $user): RedirectResponse
    {
        $this->notOneself($request, $user);

        $user->forceFill([
            'disabled_at' => now(),
            'invited_at' => null,
            // Remembered browsers stop being remembered; open sessions
            // end at their next request (StaffAccess).
            'remember_token' => Str::random(60),
        ])->save();

        return redirect('/admin/staff')->with('saved', __('admin.staff_disabled', ['name' => $user->name]));
    }

    public function enable(User $user): RedirectResponse
    {
        $user->forceFill(['disabled_at' => null])->save();

        return redirect('/admin/staff')->with('saved', __('admin.staff_enabled', ['name' => $user->name]));
    }

    public function resend(User $user): RedirectResponse
    {
        abort_if($user->invited_at === null || $user->disabled_at !== null, 404);

        $user->forceFill(['invited_at' => now()])->save();

        return redirect('/admin/staff')->with('saved', $this->invite($user));
    }

    /**
     * For the colleague whose phone went into the lake. They log in with
     * their password alone and are expected to set the factor up again.
     */
    public function resetTwoFactor(Request $request, User $user): RedirectResponse
    {
        $this->notOneself($request, $user);

        $user->forceFill([
            'totp_secret' => null,
            'totp_confirmed_at' => null,
            'totp_recovery_codes' => null,
            'totp_last_step' => null,
        ])->save();

        return redirect('/admin/staff')->with('saved', __('admin.staff_2fa_reset', ['name' => $user->name]));
    }

    /**
     * Send the invitation, and say honestly whether it left. When mail is
     * not working the owner still gets the link, to hand over themselves:
     * a new colleague should not wait on an SMTP password.
     */
    private function invite(User $user): string
    {
        try {
            Mail::to($user->email)->send(new StaffInvite($user));

            return (string) __('admin.staff_invited', ['email' => $user->email, 'hours' => StaffInvite::HOURS]);
        } catch (Throwable $e) {
            report($e);

            return (string) __('admin.staff_invite_unsent', ['link' => StaffInvite::link($user)]);
        }
    }

    private function notOneself(Request $request, User $user): void
    {
        abort_if($request->user()?->is($user) === true, 403, (string) __('admin.staff_not_yourself'));
    }
}
