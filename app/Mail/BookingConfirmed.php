<?php

declare(strict_types=1);

namespace App\Mail;

use App\Domain\Invoicing\InvoiceRenderer;
use App\Models\Booking;
use App\Support\Hotel\HotelSettings;
use App\Support\Mail\Wording;
use App\Support\Routing\Localization;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * The guest's confirmation (§13), rendered in the language they booked in
 * — not the language of whoever's request happens to trigger the send,
 * which for a webhook is the provider's.
 *
 * Queued: a slow SMTP server must never delay a booking.
 */
class BookingConfirmed extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public Booking $booking)
    {
        // The whole message in the language it is written for — dates and
        // month names included. Blade's own strings were always passed
        // the right locale; translatedFormat() follows the process's, and
        // a German guest was told to arrive on "Saturday, 21 Nov".
        $this->locale($booking->locale);
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: Wording::text('booking_subject', [
                'reference' => $this->booking->reference,
                'hotel' => app(HotelSettings::class)->name,
                'name' => $this->booking->guest?->first_name,
            ], $this->booking->locale),
        );
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.booking-confirmed', with: [
            'booking' => $this->booking,
            'manageUrl' => Localization::route('booking.manage', [
                'reference' => $this->booking->reference,
                'token' => $this->booking->manage_token,
            ], $this->booking->locale),
        ]);
    }

    /**
     * The invoice travels with the confirmation, so the guest has the
     * document without having to come back for it.
     *
     * @return array<int,Attachment>
     */
    public function attachments(): array
    {
        $invoice = $this->booking->invoice;

        if ($invoice === null) {
            // A booking confirmed before invoicing was configured still
            // gets its confirmation; a missing PDF is not a mail failure.
            return [];
        }

        return [
            Attachment::fromData(
                fn (): string => app(InvoiceRenderer::class)->render($invoice),
                $invoice->number.'.pdf',
            )->withMime('application/pdf'),
        ];
    }
}
