<?php

namespace App\Services\Tickets;

use App\Models\Event;
use App\Models\Ticket;
use App\Support\QrImage;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Str;

/** Draws the PDF of one dashboard ticket in-process (same template as before), with a locally rendered QR code. */
class TicketPdfRenderer
{
    public function binary(Ticket $ticket): string
    {
        return $this->pdf($ticket)->output();
    }

    public function filename(Ticket $ticket): string
    {
        return 'ticket-'.$ticket->ticket_number.'.pdf';
    }

    public function pdf(Ticket $ticket): \Barryvdh\DomPDF\PDF
    {
        $event = $ticket->event ?? self::resolveEvent((string) ($ticket->name ?? ''));
        $qrDataUri = QrImage::pngDataUri((string) ($ticket->qr_payload ?: $ticket->ticket_number));

        return Pdf::loadView('admin.tickets.pdf', compact('ticket', 'event', 'qrDataUri'));
    }

    /** Legacy lookup by ticket name ("Event - Type"), kept for tickets without an event_id. */
    public static function resolveEvent(string $ticketName): ?Event
    {
        $candidates = collect([
            trim((string) Str::beforeLast($ticketName, ' - ')),
            trim((string) Str::before($ticketName, ' - ')),
            trim($ticketName),
        ])->filter()->unique()->values();

        foreach ($candidates as $eventName) {
            $event = Event::query()->with('images')->where('name', $eventName)->first();
            if ($event) {
                return $event;
            }
        }

        return null;
    }
}
