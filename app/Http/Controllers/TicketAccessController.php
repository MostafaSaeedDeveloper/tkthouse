<?php

namespace App\Http\Controllers;

use App\Mail\TicketAccessLinksMail;
use App\Models\Ticket;
use App\Services\Tickets\TicketAccess;
use App\Services\Tickets\TicketPdfRenderer;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;

/**
 * S2: ticket downloads for people who are not signed in.
 *
 *  - GET /tickets/download/{grant}: the ONLY unauthenticated PDF download. The grant is random, hashed, bound to one
 *    ticket, expiring, use-limited and revocable (TicketAccess).
 *  - Old links (/t/{number}, /tickets/public/{number}/download, signed or not) no longer serve a PDF: a ticket number is
 *    guessable. They open a recovery page that sends fresh links ONLY to the e-mail addresses already on file for the
 *    ticket (holder and buyer). The page answers the same whether or not the number or e-mail exists.
 */
class TicketAccessController extends Controller
{
    private const NO_STORE = [
        'Cache-Control' => 'no-store, private, max-age=0',
        'Pragma' => 'no-cache',
        'Referrer-Policy' => 'no-referrer',
        'X-Robots-Tag' => 'noindex, nofollow',
    ];

    public function __construct(private readonly TicketAccess $access, private readonly TicketPdfRenderer $renderer)
    {
    }

    public function download(string $token)
    {
        $ticket = $this->access->redeem($token);
        if (! $ticket) {
            return $this->page(['state' => 'invalid'], 410);
        }

        return response($this->renderer->binary($ticket), 200, self::NO_STORE + [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$this->renderer->filename($ticket).'"',
        ]);
    }

    /** Old WhatsApp / confirmation links. The number is only used to offer "e-mail me this ticket". */
    public function legacy(string $ticketNumber)
    {
        return $this->page(['state' => 'legacy', 'ticketNumber' => preg_match('/^\d{8,20}$/', $ticketNumber) ? $ticketNumber : null]);
    }

    public function form()
    {
        return $this->page(['state' => 'form']);
    }

    /** Fresh links for one ticket, sent to the addresses on file for it. */
    public function sendForTicket(Request $request, string $ticketNumber)
    {
        if (preg_match('/^\d{8,20}$/', $ticketNumber) && $this->allow('ticket:'.$ticketNumber, 3, 86400)) {
            $ticket = $this->downloadable(Ticket::query()->where('ticket_number', $ticketNumber))->first();
            if ($ticket) {
                foreach ($this->addressesOnFile($ticket) as $email) {
                    Mail::to($email)->queue(new TicketAccessLinksMail($this->links(collect([$ticket]))));
                }
            }
        }

        return $this->page(['state' => 'sent']);
    }

    /** Fresh links for every recent ticket whose holder or buyer e-mail is the one entered. */
    public function sendForEmail(Request $request)
    {
        $email = mb_strtolower(trim((string) $request->validate(['email' => ['required', 'email:rfc', 'max:191']])['email']));

        if ($this->allow('email:'.hash('sha256', $email), 3, 3600)) {
            $tickets = $this->downloadable(Ticket::query())
                ->where(fn ($q) => $q->whereRaw('LOWER(holder_email) = ?', [$email])
                    ->orWhereHas('order.customer', fn ($c) => $c->whereRaw('LOWER(email) = ?', [$email])))
                ->latest('id')->limit(30)->get();

            if ($tickets->isNotEmpty()) {
                Mail::to($email)->queue(new TicketAccessLinksMail($this->links($tickets)));
            }
        }

        return $this->page(['state' => 'sent']);
    }

    /** Tickets that may still be downloaded: not canceled/refunded, not deleted, event not long over. */
    private function downloadable($query)
    {
        return $query->where('status', '!=', 'canceled')
            ->whereNotNull('ticket_number')
            ->where(fn ($q) => $q->whereNull('event_id')->orWhereHas('event', fn ($e) => $e
                ->whereRaw('COALESCE(end_date, event_date) >= ?', [now()->subDays(7)->toDateString()])));
    }

    /** @return list<string> */
    private function addressesOnFile(Ticket $ticket): array
    {
        $ticket->loadMissing('order.customer');

        return collect([$ticket->holder_email, $ticket->order?->customer?->email])
            ->filter(fn ($e) => is_string($e) && filter_var($e, FILTER_VALIDATE_EMAIL))
            ->map(fn ($e) => trim($e))->unique(fn ($e) => mb_strtolower($e))->values()->all();
    }

    /** @return list<array{name: string, number: string, url: string}> */
    private function links(Collection $tickets): array
    {
        return $tickets->reject(fn (Ticket $t) => $t->isRefundCanceled())
            ->map(fn (Ticket $t) => ['name' => (string) $t->name, 'number' => (string) $t->ticket_number, 'url' => $this->access->url($t, 'recovery')])
            ->values()->all();
    }

    /** Silent limiter: over the limit the request answers exactly like a successful one, but sends nothing. */
    private function allow(string $key, int $max, int $decaySeconds): bool
    {
        $key = 'ticket-access:'.$key;
        if (RateLimiter::tooManyAttempts($key, $max)) {
            return false;
        }
        RateLimiter::hit($key, $decaySeconds);

        return true;
    }

    private function page(array $data, int $status = 200)
    {
        return response()->view('front.tickets.access', $data + ['ticketNumber' => null], $status)->withHeaders(self::NO_STORE);
    }
}
