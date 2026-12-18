<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** S2 recovery: fresh, expiring download links, sent only to an address already on file for the tickets. */
class TicketAccessLinksMail extends Mailable
{
    use Queueable, SerializesModels;

    /** @param list<array{name: string, number: string, url: string}> $links */
    public function __construct(public array $links)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your TKT House ticket download links');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.tickets.access-links');
    }
}
