<?php

declare(strict_types=1);

use App\Enums\Role;
use App\Http\Middleware\StaffAccess;
use App\Mail\StaffInvite;
use App\Mail\StaffPasswordReset;
use App\Models\User;
use App\Support\Security\Access;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;

/**
 * Staff accounts (§14): who may open what, how a new colleague gets in,
 * and how anybody gets back in.
 */
function staffMember(Role $role, array $attrs = []): User
{
    $user = User::factory()->create(array_merge(['password' => Hash::make('correct horse battery')], $attrs));
    $user->forceFill(['role' => $role])->save();

    return $user;
}

it('has decided, for every screen in the panel, whose it is', function (): void {
    $undecided = [];

    foreach (Route::getRoutes() as $route) {
        if (! in_array(StaffAccess::class, $route->gatherMiddleware(), true)) {
            continue;
        }

        // Unnamed, or named and in no list: either way it would fall to
        // "owner only" silently, and the next person to add a screen
        // should be told rather than find out from a receptionist.
        if (Access::classify($route->getName()) === null) {
            $undecided[] = $route->uri();
        }
    }

    expect($undecided)->toBe([]);
});

it('keeps every existing account an owner', function (): void {
    expect(User::factory()->create()->refresh()->role)->toBe(Role::Owner)
        ->and((new User)->role)->toBe(Role::Owner);
});

it('does not take a role from a form', function (): void {
    $user = User::query()->create(['name' => 'A', 'email' => 'a@hotel.example', 'password' => 'x', 'role' => 'housekeeping']);

    expect($user->refresh()->role)->toBe(Role::Owner);
});

it('gives the front desk to reception, and nothing behind it', function (): void {
    $reception = staffMember(Role::Reception);

    $this->actingAs($reception)->get('/admin/front-desk')->assertOk()
        ->assertSee('href="/admin/bookings"', false)
        ->assertDontSee('href="/admin/settings"', false)
        ->assertDontSee('href="/admin/rate-plans"', false)
        ->assertDontSee('href="/admin/staff"', false)
        // Nor a warning about a screen that is not theirs to open.
        ->assertDontSee('href="/admin/mail"', false);

    $this->actingAs($reception)->get('/admin/bookings')->assertOk();
    $this->actingAs($reception)->get('/admin/security')->assertOk();

    // A wrong turn is sent home with a sentence; a posted form is refused.
    $this->actingAs($reception)->get('/admin/settings')
        ->assertRedirect('/admin/front-desk')
        ->assertSessionHasErrors('access');
    $this->actingAs($reception)->get('/admin/rate-plans')->assertRedirect('/admin/front-desk');
    $this->actingAs($reception)->get('/admin/guests/export-consenting')->assertRedirect('/admin/front-desk');
    $this->actingAs($reception)->post('/admin/settings', [])->assertForbidden();
    $this->actingAs($reception)->post('/admin/staff', ['name' => 'X', 'email' => 'x@hotel.example', 'role' => 'owner'])->assertForbidden();
    $this->actingAs($reception)->post('/admin/bookings/1/payments/1/refund')->assertForbidden();

    expect(User::query()->where('email', 'x@hotel.example')->exists())->toBeFalse();
});

it('gives a manager the business and not the machinery', function (): void {
    $manager = staffMember(Role::Manager);

    $this->actingAs($manager)->get('/admin/rate-plans')->assertOk();
    $this->actingAs($manager)->get('/admin/reports')->assertOk();
    $this->actingAs($manager)->get('/admin/mail')->assertRedirect('/admin/front-desk');
    $this->actingAs($manager)->get('/admin/staff')->assertRedirect('/admin/front-desk');
    $this->actingAs($manager)->get('/admin/update')->assertRedirect('/admin/front-desk');
});

it('lands housekeeping on the only list it has', function (): void {
    staffMember(Role::Housekeeping, ['email' => 'maid@hotel.example']);

    $this->post('/admin/login', ['email' => 'maid@hotel.example', 'password' => 'correct horse battery'])
        ->assertRedirect('/admin/housekeeping');

    $this->get('/admin/housekeeping')->assertOk()->assertDontSee('href="/admin/front-desk"', false);
    $this->get('/admin')->assertRedirect('/admin/housekeeping');
    $this->get('/admin/front-desk')->assertRedirect('/admin/housekeeping');
    $this->get('/admin/bookings')->assertRedirect('/admin/housekeeping');
});

it('invites a colleague with a link to their own password, good once', function (): void {
    Mail::fake();
    $owner = staffMember(Role::Owner);

    $this->actingAs($owner)->post('/admin/staff', ['name' => 'Rita', 'email' => 'rita@hotel.example', 'role' => 'reception'])
        ->assertRedirect('/admin/staff');

    $rita = User::query()->where('email', 'rita@hotel.example')->sole();
    expect($rita->role)->toBe(Role::Reception)->and($rita->invited_at)->not->toBeNull();

    Mail::assertSent(StaffInvite::class, fn (StaffInvite $mail): bool => $mail->hasTo('rita@hotel.example'));

    $link = StaffInvite::link($rita);
    auth()->logout();

    // Somebody else's number in the same link is somebody else's signature.
    $this->get(str_replace('/invite/'.$rita->id, '/invite/'.$owner->id, $link))->assertForbidden();

    $this->get($link)->assertOk()->assertSee('rita@hotel.example');
    $this->post($link, ['password' => 'short', 'password_confirmation' => 'short'])->assertSessionHasErrors('password');
    $this->post($link, ['password' => 'a long enough password', 'password_confirmation' => 'a long enough password'])
        ->assertRedirect('/admin/front-desk');

    $this->assertAuthenticatedAs($rita);
    expect($rita->refresh()->invited_at)->toBeNull()
        ->and(Hash::check('a long enough password', $rita->password))->toBeTrue();

    auth()->logout();
    $this->get($link)->assertStatus(410);
    $this->post($link, ['password' => 'another long password', 'password_confirmation' => 'another long password'])->assertStatus(410);
});

it('hands the owner the link when the invitation cannot be mailed', function (): void {
    Mail::shouldReceive('to')->andThrow(new RuntimeException('smtp is down'));

    $this->actingAs(staffMember(Role::Owner))
        ->post('/admin/staff', ['name' => 'Rita', 'email' => 'rita@hotel.example', 'role' => 'reception'])
        ->assertSessionHas('saved', fn (string $said): bool => str_contains($said, '/admin/invite/'));
});

it('does not let an owner demote or switch off themselves', function (): void {
    $owner = staffMember(Role::Owner);

    $this->actingAs($owner)->post('/admin/staff/'.$owner->id, ['name' => 'Me', 'role' => 'housekeeping'])->assertForbidden();
    $this->actingAs($owner)->post('/admin/staff/'.$owner->id.'/disable')->assertForbidden();

    expect($owner->refresh()->role)->toBe(Role::Owner)->and($owner->disabled_at)->toBeNull();
});

it('changes a role, and it holds at the next request', function (): void {
    $owner = staffMember(Role::Owner);
    $other = staffMember(Role::Manager);

    $this->actingAs($owner)->post('/admin/staff/'.$other->id, ['name' => $other->name, 'role' => 'housekeeping'])->assertRedirect('/admin/staff');
    $this->actingAs($owner)->post('/admin/staff/'.$other->id, ['name' => $other->name, 'role' => 'emperor'])->assertSessionHasErrors('role');

    expect($other->refresh()->role)->toBe(Role::Housekeeping);
    $this->flushSession();
    $this->actingAs($other)->get('/admin/rate-plans')->assertRedirect('/admin/housekeeping');
});

it('ends a switched-off account at once, at the door and inside', function (): void {
    $owner = staffMember(Role::Owner);
    $gone = staffMember(Role::Reception, ['email' => 'gone@hotel.example']);

    $this->post('/admin/login', ['email' => 'gone@hotel.example', 'password' => 'correct horse battery'])->assertRedirect('/admin/front-desk');
    $this->get('/admin/front-desk')->assertOk();

    $gone->forceFill(['disabled_at' => now()])->save();

    // The session that was open a moment ago.
    // (A test keeps the guard, and the user it loaded, between requests;
    // a real request reads the account again.)
    auth()->forgetGuards();
    $this->get('/admin/front-desk')->assertRedirect('/admin/login');
    $this->assertGuest();

    // And the password, which is still the right one.
    $this->post('/admin/login', ['email' => 'gone@hotel.example', 'password' => 'correct horse battery'])->assertSessionHasErrors('email');
    $this->assertGuest();

    $this->actingAs($owner)->post('/admin/staff/'.$gone->id.'/enable')->assertRedirect('/admin/staff');
    auth()->logout();
    $this->post('/admin/login', ['email' => 'gone@hotel.example', 'password' => 'correct horse battery'])->assertRedirect('/admin/front-desk');
});

it('lets an owner clear a colleague\'s lost second factor', function (): void {
    $owner = staffMember(Role::Owner);
    $other = staffMember(Role::Reception);
    $other->forceFill(['totp_secret' => 'JBSWY3DPEHPK3PXP', 'totp_confirmed_at' => now(), 'totp_recovery_codes' => ['x']])->save();

    $this->actingAs($owner)->post('/admin/staff/'.$other->id.'/2fa')->assertRedirect('/admin/staff');

    expect($other->refresh()->hasTwoFactor())->toBeFalse();
});

it('mails a way back in, and says the same thing to a stranger', function (): void {
    Mail::fake();
    $user = staffMember(Role::Reception, ['email' => 'rita@hotel.example']);
    $disabled = staffMember(Role::Reception, ['email' => 'gone@hotel.example']);
    $disabled->forceFill(['disabled_at' => now()])->save();

    $this->get('/admin/forgot')->assertOk();

    foreach (['nobody@hotel.example', 'gone@hotel.example', 'rita@hotel.example'] as $address) {
        $this->post('/admin/forgot', ['email' => $address])
            ->assertRedirect('/admin/login')
            ->assertSessionHas('status', __('admin.reset_sent'));
    }

    $token = null;
    Mail::assertSent(StaffPasswordReset::class, 1);
    Mail::assertSent(StaffPasswordReset::class, function (StaffPasswordReset $mail) use (&$token): bool {
        $token = $mail->token;

        return $mail->hasTo('rita@hotel.example');
    });

    $this->get('/admin/reset/'.$token.'?email=rita@hotel.example')->assertOk();

    $new = ['password' => 'a brand new password', 'password_confirmation' => 'a brand new password'];

    // The right token for the wrong address is no token.
    $this->post('/admin/reset', $new + ['token' => $token, 'email' => 'gone@hotel.example'])->assertSessionHasErrors('email');
    $this->post('/admin/reset', $new + ['token' => $token, 'email' => 'rita@hotel.example'])
        ->assertRedirect('/admin/login')
        ->assertSessionHas('status', __('admin.reset_done'));

    expect(Hash::check('a brand new password', $user->refresh()->password))->toBeTrue();
    $this->assertGuest();

    // Once.
    $this->post('/admin/reset', ['token' => $token, 'email' => 'rita@hotel.example', 'password' => 'yet another password', 'password_confirmation' => 'yet another password'])
        ->assertSessionHasErrors('email');

    $this->post('/admin/login', ['email' => 'rita@hotel.example', 'password' => 'a brand new password'])->assertRedirect('/admin/front-desk');
});

it('writes both staff mails in the reader\'s language', function (): void {
    $user = staffMember(Role::Reception, ['locale' => 'de']);

    expect((new StaffInvite($user))->render())->toContain('Willkommen im Team')->toContain('/admin/invite/'.$user->id)
        ->and((new StaffPasswordReset($user, 'tok'))->render())->toContain('Neues Passwort')->toContain('/admin/reset/tok');
});

it('has no mailed reset at all where the hotel switched it off', function (): void {
    Mail::fake();
    config(['doba.admin.password_reset' => false]);
    staffMember(Role::Owner, ['email' => 'owner@hotel.example']);

    $this->get('/admin/login')->assertOk()->assertDontSee('/admin/forgot');
    $this->get('/admin/forgot')->assertNotFound();
    $this->post('/admin/forgot', ['email' => 'owner@hotel.example'])->assertNotFound();
    $this->get('/admin/reset/anything')->assertNotFound();

    Mail::assertNothingSent();
});

it('resets nobody on a public demo', function (): void {
    Mail::fake();
    config(['doba.demo.enabled' => true]);
    staffMember(Role::Owner, ['email' => 'demo@hotel.example']);

    $this->post('/admin/forgot', ['email' => 'demo@hotel.example'])->assertRedirect('/admin/login');

    Mail::assertNothingSent();
});
