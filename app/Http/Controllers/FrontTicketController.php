<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\IssuedTicket;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class FrontTicketController extends Controller
{
    /** A ticket page or file is personal and admits someone to an event: never cache or forward it. */
    private const NO_STORE = [
        'Cache-Control' => 'no-store, private, max-age=0',
        'Pragma' => 'no-cache',
        'Referrer-Policy' => 'no-referrer',
    ];

    public function show(Request $request, IssuedTicket $ticket)
    {
        $this->authorizeTicket($request, $ticket);

        $ticket->load(['order', 'dashboardTicket', 'orderItem.event']);

        return response()->view('front.tickets.show', ['ticket' => $ticket, 'event' => $ticket->orderItem?->event])
            ->withHeaders(self::NO_STORE);
    }

    public function download(Request $request, IssuedTicket $ticket)
    {
        $this->authorizeTicket($request, $ticket);
        abort_if($ticket->dashboardTicket?->isRefundCanceled(), 410, 'This ticket was canceled after a refund.');

        $event = $this->resolveEvent($ticket->ticket_name ?? '');
        $qrDataUri = $ticket->qrUrl();

        $pdf = Pdf::loadView('front.tickets.pdf', compact('ticket', 'event', 'qrDataUri'));

        return $pdf->download('ticket-'.$ticket->ticket_number.'.pdf')->withHeaders(self::NO_STORE);
    }

    /** Apple Wallet pass (.pkpass) for one of the signed-in customer's own, still-valid tickets. */
    public function wallet(Request $request, IssuedTicket $ticket)
    {
        $this->authorizeTicket($request, $ticket);
        abort_unless(\App\Services\Wallet\ApplePassBuilder::configured(), 404);

        $ticket->load(['dashboardTicket', 'orderItem.event']);
        $event = $ticket->orderItem?->event ?? $this->resolveEvent($ticket->ticket_name ?? '');
        abort_unless(\App\Support\CustomerPortal::qrVisible($ticket, $event), 410, 'This ticket can no longer be used.');

        $path = app(\App\Services\Wallet\ApplePassBuilder::class)->build($ticket, $event);

        return response()->download($path, 'ticket-'.$ticket->ticket_number.'.pkpass', [
            'Content-Type' => 'application/vnd.apple.pkpass',
        ] + self::NO_STORE)->deleteFileAfterSend(true);
    }

    /** Only the account that owns the paid order (or the verified holder of a gifted ticket) may open a ticket. */
    private function authorizeTicket(Request $request, IssuedTicket $ticket): void
    {
        $user = $request->user();
        abort_unless($user, 403);

        abort_unless(IssuedTicket::query()->ownedByCustomer($user)->whereKey($ticket->id)->exists(), 403);
    }

    private function resolveEvent(string $ticketName): ?Event
    {
        $candidates = collect([
            trim((string) Str::beforeLast($ticketName, ' - ')),
            trim((string) Str::before($ticketName, ' - ')),
            trim($ticketName),
        ])->filter()->unique()->values();

        foreach ($candidates as $eventName) {
            $event = Event::query()
                ->with('images')
                ->where('name', $eventName)
                ->first();

            if ($event) {
                return $event;
            }
        }

        return null;
    }
}
