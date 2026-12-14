<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\User;
use App\Support\Hotel\HotelSettings;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The way back into the panel for somebody who forgot their password
 * (§14). Until this existed the only way back was a shell command, and
 * most hotels on shared hosting do not have a shell.
 *
 * Sent at once and not queued: the person is looking at their inbox, and
 * a link that is good for an hour should not spend part of it in a queue.
 */
class StaffPasswordReset extends Mailable
{
    public function __construct(public User $user, public string $token)
    {
        $this->locale($user->locale ?: (string) config('app.locale'));
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: '['.app(HotelSettings::class)->name.'] '.__('mail.staff_reset_subject'),
        );
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.staff-link', with: [
            'kind' => 'reset',
            'lines' => [
                __('mail.staff_reset_body', ['hotel' => app(HotelSettings::class)->name]),
            ],
            'url' => url('/admin/reset/'.$this->token.'?email='.urlencode($this->user->email)),
            'footnote' => __('mail.staff_reset_expiry', ['minutes' => (int) config('auth.passwords.users.expire')]),
        ]);
    }
}
