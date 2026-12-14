<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\User;
use App\Support\Hotel\HotelSettings;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Facades\URL;

/**
 * An account for a new member of staff (§14), as a link to choose their
 * own password.
 *
 * The owner never types a password for somebody else: a password two
 * people have seen is one nobody can be held to, and the usual way it
 * travels is a sticky note on the reception monitor.
 */
class StaffInvite extends Mailable
{
    /** How long an invitation waits. A weekend, and the Monday after it. */
    public const HOURS = 72;

    public function __construct(public User $user)
    {
        $this->locale($user->locale ?: (string) config('app.locale'));
    }

    /**
     * Signed over the path alone, so it still verifies behind a proxy
     * that the app sees as http while the guest of honour sees https.
     */
    public static function link(User $user): string
    {
        return url(URL::temporarySignedRoute('admin.invite', now()->addHours(self::HOURS), ['user' => $user->id], absolute: false));
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: '['.app(HotelSettings::class)->name.'] '.__('mail.staff_invite_subject'),
        );
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.staff-link', with: [
            'kind' => 'invite',
            'lines' => [
                __('mail.staff_invite_body', [
                    'hotel' => app(HotelSettings::class)->name,
                    'role' => $this->user->role->label(),
                ]),
                __('mail.staff_invite_login', ['email' => $this->user->email]),
            ],
            'url' => self::link($this->user),
            'footnote' => __('mail.staff_invite_expiry', ['hours' => self::HOURS]),
        ]);
    }
}
