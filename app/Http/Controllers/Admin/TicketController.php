<?php

namespace App\Http\Controllers\Admin;

use App\Mail\AdminTicketIssuedMail;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\IssuedTicket;
use App\Models\Ticket;
use Illuminate\Support\Facades\Auth;
use App\Models\ScanLog;
use App\Services\UltramsgWhatsappService;
use App\Support\SystemSettings;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Throwable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class TicketController extends Controller
{
    public function index(Request $request)
    {
        $managedEvents = $request->user()?->managedEvents ?? collect();
        $managedEventNames = $managedEvents->pluck('name')->all();

        $ticketsQuery = Ticket::query()->with('order')
            ->where(function ($query) {
                $query->whereNull('source')->orWhere('source', '!=', 'guest_list');
            });

        $this->applyManagedEventScopeToTicketsQuery($ticketsQuery, $managedEvents);

        // Order Assignment: only tickets that belong to orders the user may see.
        if (\App\Orders\OrderAccess::scoped($request->user())) {
            $ticketsQuery->whereHas('order', fn ($o) => $o->visibleTo($request->user()));
        }

        if ($request->filled('status')) {
            $ticketsQuery->where('status', $request->string('status'));
        }

        if ($request->filled('event_name')) {
            $eventName = trim((string) $request->input('event_name'));
            $ticketsQuery->where(function ($query) use ($eventName) {
                $query->where('name', 'like', $eventName.' - %')
                    ->orWhere('name', $eventName);
            });
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $ticketsQuery->where(function ($query) use ($search) {
                $query->where('ticket_number', 'like', "%{$search}%")
                    ->orWhere('holder_name', 'like', "%{$search}%")
                    ->orWhere('holder_email', 'like', "%{$search}%");
            });
        }

        $tickets = $ticketsQuery->latest()->paginate(15)->withQueryString();

        $eventNames = Event::query()
            ->when(! empty($managedEventNames), fn (Builder $query) => $query->whereIn('name', $managedEventNames))
            ->orderBy('name')
            ->pluck('name');

        return view('admin.tickets.index', compact('tickets', 'eventNames'));
    }

    public function create()
    {
        return view('admin.tickets.create');
    }

    public function store(Request $request)
    {
        $validated = $this->validateTicket($request);

        $ticketNumber = $this->generateTicketNumber();

        Ticket::create($validated + [
            'name' => $validated['holder_name'] ?? 'Ticket',
            'source' => 'standard',
            'ticket_number' => $ticketNumber,
            'qr_payload' => $ticketNumber,
            'issued_at' => now(),
        ]);

        return redirect()->route('admin.tickets.index')->with('success', 'Ticket created successfully.');
    }

    public function show(Request $request, Ticket $ticket)
    {
        $this->guardAssignedTicket($request, $ticket);
        $this->abortIfTicketOutsideManagedEvent($request, $ticket);

        $ticket->load('order');
        $whatsappEnabled = (bool) SystemSettings::get('whatsapp_ticket_sending_enabled', true);

        $scanLogs = ScanLog::query()
            ->with('scannerUser')
            ->where('ticket_id', $ticket->id)
            ->where('action', 'status_update')
            ->latest('scanned_at')
            ->take(30)
            ->get();

        return view('admin.tickets.show', compact('ticket', 'whatsappEnabled', 'scanLogs'));
    }

    public function edit(Request $request, Ticket $ticket)
    {
        $this->guardAssignedTicket($request, $ticket);
        $this->abortIfTicketOutsideManagedEvent($request, $ticket);

        $ticket->load('order');

        return view('admin.tickets.edit', compact('ticket'));
    }

    public function update(Request $request, Ticket $ticket)
    {
        $this->guardAssignedTicket($request, $ticket);
        $this->abortIfTicketOutsideManagedEvent($request, $ticket);

        $validated = $this->validateTicket($request);

        // A ticket invalidated by a confirmed refund can never be re-opened from here (nor by the scanner).
        if ($ticket->isRefundCanceled() && $validated['status'] !== 'canceled') {
            return back()->withErrors(['status' => 'This ticket was canceled by a confirmed refund and cannot be reactivated.'])->withInput();
        }

        $ticket->update($validated);

        return redirect()->route('admin.tickets.show', $ticket)->with('success', 'Ticket updated successfully.');
    }

    public function destroy(Request $request, Ticket $ticket)
    {
        $this->guardAssignedTicket($request, $ticket);
        $this->abortIfTicketOutsideManagedEvent($request, $ticket);

        if ($ticket->isRefundCanceled()) {
            return back()->with('error', 'A ticket canceled by a refund is part of the financial record and cannot be deleted.');
        }

        $ticket->delete();

        activity('tickets')->performedOn($ticket)->causedBy($request->user())->log('Ticket moved to trash');

        $message = 'Ticket moved to trash. You can restore it from Deleted Tickets.';

        if ($request->input('redirect_to') === 'guest-list') {
            return redirect()->route('admin.guest-list.index')->with('success', $message);
        }

        return redirect()->route('admin.tickets.index')->with('success', $message);
    }

    /** Trash: soft-deleted tickets (guest-list ones included). Super Admin only. */
    public function trash(Request $request)
    {
        abort_unless(\App\Orders\OrderAccess::isSuper($request->user()), 403);

        $managedEvents = $request->user()?->managedEvents ?? collect();

        $query = Ticket::onlyTrashed()->with('order')
            ->where(fn ($q) => $q->where('source', '!=', 'guest_list')->orWhereNull('source')->orWhere(fn ($g) => $g->guestListVisibleTo($request->user())));

        $this->applyManagedEventScopeToTicketsQuery($query, $managedEvents);

        if (\App\Orders\OrderAccess::scoped($request->user())) {
            $query->where(fn ($q) => $q->where('source', 'guest_list')->orWhereHas('order', fn ($o) => $o->visibleTo($request->user())));
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where(fn ($q) => $q->where('ticket_number', 'like', "%{$search}%")
                ->orWhere('holder_name', 'like', "%{$search}%")
                ->orWhere('holder_email', 'like', "%{$search}%"));
        }

        $tickets = $query->orderByDesc('deleted_at')->orderByDesc('id')->paginate(15)->withQueryString();

        return view('admin.tickets.trash', compact('tickets'));
    }

    public function restore(Request $request, int $ticket)
    {
        abort_unless(\App\Orders\OrderAccess::isSuper($request->user()), 403);

        $target = Ticket::onlyTrashed()->findOrFail($ticket);
        $this->guardAssignedTicket($request, $target);
        $this->abortIfTicketOutsideManagedEvent($request, $target);

        $target->restore();

        activity('tickets')->performedOn($target)->causedBy($request->user())->log('Ticket restored from trash');

        return redirect()->route('admin.tickets.trash')->with('success', 'Ticket restored successfully.');
    }

    public function sendEmail(Request $request, Ticket $ticket)
    {
        $this->guardAssignedTicket($request, $ticket);
        $this->abortIfTicketOutsideManagedEvent($request, $ticket);

        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
        ]);

        $ticket->loadMissing('order');
        $qrDataUri = $this->qrDataUri($ticket);
        $event = $this->resolveEvent($ticket->name ?? '');

        $pdf = Pdf::loadView('admin.tickets.pdf', compact('ticket', 'qrDataUri', 'event'))->output();
        $issuedTicket = IssuedTicket::query()
            ->where('ticket_number', $ticket->ticket_number)
            ->first();

        $showUrl = $issuedTicket
            ? route('front.tickets.show', $issuedTicket)
            : route('front.account.tickets');

        Mail::to($data['email'])->send(new AdminTicketIssuedMail(
            ticket: $ticket,
            showUrl: $showUrl,
            recipientEmail: $data['email'],
            pdfBinary: $pdf,
        ));

        return back()->with('success', 'Ticket sent by email successfully.');
    }

    public function sendWhatsapp(Request $request, Ticket $ticket, UltramsgWhatsappService $whatsappService)
    {
        $this->guardAssignedTicket($request, $ticket);
        $this->abortIfTicketOutsideManagedEvent($request, $ticket);

        if (! (bool) SystemSettings::get('whatsapp_ticket_sending_enabled', true)) {
            return back()->with('error', 'WhatsApp ticket sending is disabled from settings.');
        }

        $data = $request->validate([
            'phone' => ['required', 'string', 'max:255'],
        ]);

        try {
            $sent = $whatsappService->sendTicket($ticket, $data['phone']);

            if (! $sent) {
                return back()->with('error', 'Ticket phone is missing or invalid.');
            }

            return back()->with('success', 'Ticket sent by WhatsApp successfully.');
        } catch (Throwable $exception) {
            report($exception);

            return back()->with('error', 'Unable to send WhatsApp message right now.');
        }
    }

    public function download(Request $request, Ticket $ticket)
    {
        $this->guardAssignedTicket($request, $ticket);
        $this->abortIfTicketOutsideManagedEvent($request, $ticket);

        $ticket->loadMissing('order');
        $qrDataUri = $this->qrDataUri($ticket);
        $event = $this->resolveEvent($ticket->name ?? '');

        $pdf = Pdf::loadView('admin.tickets.pdf', compact('ticket', 'qrDataUri', 'event'));

        return $pdf->download('ticket-'.$ticket->ticket_number.'.pdf');
    }


    public function scannerLogin()
    {
        if (auth()->check() && auth()->user()?->can('scanner.access')) {
            return redirect()->route('admin.tickets.scanner');
        }

        return view('admin.tickets.scanner-login');
    }

    public function scannerLoginSubmit(Request $request)
    {
        $data = $request->validate([
            'username' => ['required', 'string'],
            'password' => ['required', 'string'],
        ]);

        if (! Auth::attempt(['username' => $data['username'], 'password' => $data['password'], 'is_active' => true])) {
            return back()->withErrors(['username' => 'Invalid credentials.'])->withInput();
        }

        $request->session()->regenerate();

        if (! (auth()->user()?->can('scanner.access') || auth()->user()?->hasRole('scanner'))) {
            // Correct credentials but no scanner rights: do not leave the session logged in.
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            abort(403);
        }

        auth()->user()?->forceFill([
            'last_login_at' => now(),
            'last_login_ip' => $request->ip(),
        ])->save();

        ScanLog::create([
            'action' => 'scanner_login',
            'scanned_by_user_id' => auth()->id(),
            'scanner_name' => auth()->user()?->name,
            'ip_address' => $request->ip(),
            'user_agent' => (string) $request->userAgent(),
            'scanned_at' => now(),
        ]);

        return redirect()->route('admin.tickets.scanner');
    }


    public function scannerLogout(Request $request)
    {
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('front.scanner.login');
    }

    public function scanner(Request $request)
    {
        $this->ensureScannerAccess();

        $payload = trim((string) $request->input('code'));
        if ($payload === '') {
            return view('admin.tickets.scanner');
        }

        $ticket = $this->findScannedTicket($payload, $request->user()?->managedEvents ?? collect());

        if (! $ticket) {
            return view('admin.tickets.scanner', ['lastCode' => $payload, 'errorMessage' => 'Ticket not found.']);
        }

        if ($ticket->isRefundCanceled()) {
            $this->logRefundRejection($request, $ticket, $payload, 'lookup_rejected_refunded');

            return $this->refundRejectionResponse($request, $ticket, $payload);
        }

        if ($ticket->status === 'canceled') {
            $this->logRefundRejection($request, $ticket, $payload, 'lookup_rejected_canceled');

            return $this->canceledRejectionResponse($request, $ticket, $payload);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'message' => 'Ticket found.',
                'html' => view('admin.tickets.partials.scanner-result', ['ticket' => $ticket])->render(),
            ]);
        }

        return view('admin.tickets.scanner', ['ticket' => $ticket, 'lastCode' => $payload]);
    }

    public function scannerLookup(Request $request)
    {
        $this->ensureScannerAccess();

        $payload = trim((string) $request->input('code'));
        $request->validate([
            'code' => ['required', 'string', 'max:1000'],
        ]);

        $ticketNumber = $this->extractTicketNumber($payload);
        $ticket = $this->findScannedTicket($payload, $request->user()?->managedEvents ?? collect());

        if (! $ticket) {
            ScanLog::create([
                'ticket_number' => $ticketNumber,
                'action' => 'lookup_failed',
                'payload' => $payload,
                'scanned_by_user_id' => auth()->id(),
                'scanner_name' => auth()->user()?->name,
                'ip_address' => $request->ip(),
                'user_agent' => (string) $request->userAgent(),
                'scanned_at' => now(),
            ]);

            if ($request->expectsJson()) {
                return response()->json([
                    'ok' => false,
                    'message' => 'Ticket not found. Please scan again or type the correct ticket number.',
                    'html' => view('admin.tickets.partials.scanner-result', ['ticket' => null])->render(),
                ], 404);
            }

            return view('admin.tickets.scanner', ['lastCode' => $payload, 'errorMessage' => 'Ticket not found. Please scan again or type the correct ticket number.']);
        }

        // Server-side rule, independent of any label on the page: a refunded ticket is never admitted, in any session.
        if ($ticket->isRefundCanceled()) {
            $this->logRefundRejection($request, $ticket, $payload, 'lookup_rejected_refunded');

            return $this->refundRejectionResponse($request, $ticket, $payload);
        }

        if ($ticket->status === 'canceled') {
            $this->logRefundRejection($request, $ticket, $payload, 'lookup_rejected_canceled');

            return $this->canceledRejectionResponse($request, $ticket, $payload);
        }

        ScanLog::create([
            'ticket_id' => $ticket->id,
            'event_id' => $ticket->event_id,
            'event_name' => $ticket->eventLabel(),
            'ticket_number' => $ticket->ticket_number,
            'action' => 'lookup_success',
            'previous_status' => $ticket->status,
            'new_status' => $ticket->status,
            'payload' => $payload,
            'scanned_by_user_id' => auth()->id(),
            'scanner_name' => auth()->user()?->name,
            'ip_address' => $request->ip(),
            'user_agent' => (string) $request->userAgent(),
            'scanned_at' => now(),
        ]);

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'message' => 'Ticket found.',
                'html' => view('admin.tickets.partials.scanner-result', ['ticket' => $ticket])->render(),
            ]);
        }

        return view('admin.tickets.scanner', ['ticket' => $ticket, 'lastCode' => $payload]);
    }

    public function scannerStatus(Request $request, Ticket $ticket, \App\Services\Tickets\TicketCheckIn $checkIn)
    {
        $this->abortIfTicketOutsideManagedEvent($request, $ticket);

        $this->ensureScannerAccess();

        $data = $request->validate([
            'status' => ['required', 'in:not_checked_in,checked_in,canceled'],
        ]);

        // One check-in engine for every scanner: refund, staff cancellation and duplicates are decided under a row lock.
        $outcome = $checkIn->apply($ticket, $data['status'], $request->user(), [
            'ip' => $request->ip(),
            'user_agent' => (string) $request->userAgent(),
        ]);
        $ticket = $outcome['ticket'];
        $back = redirect()->route('admin.tickets.scanner', ['code' => $ticket->ticket_number]);

        return match ($outcome['result']) {
            \App\Services\Tickets\TicketCheckIn::REFUNDED => $back->with('error', 'REFUNDED / CANCELED — '.$ticket->refundCancellationText().'. Entry is not allowed.'),
            \App\Services\Tickets\TicketCheckIn::CANCELED => $back->with('error', 'CANCELED — this ticket was canceled by staff. Entry is not allowed. Only an administrator can reactivate it.'),
            \App\Services\Tickets\TicketCheckIn::ALREADY_CHECKED_IN => $back->with('error', 'ALREADY CHECKED IN'.(($when = $ticket->checked_in_at?->format('d M Y, H:i')) ? ' at '.$when : '').'. Entry is not allowed twice.'),
            \App\Services\Tickets\TicketCheckIn::NOT_FOUND => redirect()->route('admin.tickets.scanner')->with('error', 'Ticket not found.'),
            default => $back->with('success', 'Ticket status updated successfully.'),
        };
    }


    /** Audit trail of a refused scan. Uses its own action names so it never counts as a successful scan or check-in. */
    private function logRefundRejection(Request $request, Ticket $ticket, string $payload, string $action): void
    {
        ScanLog::create([
            'ticket_id' => $ticket->id,
            'event_id' => $ticket->event_id,
            'event_name' => $ticket->eventLabel(),
            'ticket_number' => $ticket->ticket_number,
            'action' => $action,
            'previous_status' => $ticket->status,
            'new_status' => $ticket->status,
            'payload' => $payload,
            'scanned_by_user_id' => auth()->id(),
            'scanner_name' => auth()->user()?->name,
            'ip_address' => $request->ip(),
            'user_agent' => (string) $request->userAgent(),
            'scanned_at' => now(),
        ]);
    }

    private function refundRejectionResponse(Request $request, Ticket $ticket, string $payload)
    {
        $message = 'REFUNDED / CANCELED — '.$ticket->refundCancellationText().'. Entry is not allowed.';

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => false,
                'admit' => false,
                'code' => 'refunded',
                'message' => $message,
                'html' => view('admin.tickets.partials.scanner-result', ['ticket' => $ticket])->render(),
            ], 409);
        }

        return view('admin.tickets.scanner', ['ticket' => $ticket, 'lastCode' => $payload, 'errorMessage' => $message]);
    }

    /** A ticket canceled by staff (not by a refund) is refused like a refunded one; only an admin edit can reactivate it. */
    private function canceledRejectionResponse(Request $request, Ticket $ticket, string $payload)
    {
        $message = 'CANCELED — this ticket was canceled by staff. Entry is not allowed.';

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => false,
                'admit' => false,
                'code' => 'canceled',
                'message' => $message,
                'html' => view('admin.tickets.partials.scanner-result', ['ticket' => $ticket])->render(),
            ], 409);
        }

        return view('admin.tickets.scanner', ['ticket' => $ticket, 'lastCode' => $payload, 'errorMessage' => $message]);
    }

    /**
     * Limits a ticket query to the given events. A ticket is matched by its event_id; only legacy tickets without one
     * fall back to the "Event - Type" name convention (exact name or "name - ", wildcards escaped).
     *
     * @param \Illuminate\Support\Collection<int, Event> $events empty = no limit
     */
    private function applyManagedEventScopeToTicketsQuery(Builder $query, $events): void
    {
        \App\Services\Tickets\TicketCheckIn::scopeToEvents($query, collect($events));
    }

    private function abortIfTicketOutsideManagedEvent(Request $request, Ticket $ticket): void
    {
        $events = $request->user()?->managedEvents ?? collect();
        if ($events->isEmpty()) {
            return;
        }

        if ($ticket->event_id !== null) {
            abort_unless($events->contains('id', $ticket->event_id), 403);

            return;
        }

        $ticketName = (string) ($ticket->name ?? '');
        $matches = $events->pluck('name')->contains(
            fn ($name) => $ticketName === $name || str_starts_with($ticketName, $name.' - ')
        );

        abort_unless($matches, 403);
    }

    private function validateTicket(Request $request): array
    {
        return $request->validate([
            'description' => ['nullable', 'string'],
            'status' => ['required', 'in:not_checked_in,checked_in,canceled'],
            'holder_name' => ['nullable', 'string', 'max:255'],
            'holder_email' => ['nullable', 'email', 'max:255'],
            'holder_phone' => ['nullable', 'string', 'max:255'],
        ]);
    }


    private function generateTicketNumber(): string
    {
        do {
            $ticketNumber = (string) random_int(1000000000, 9999999999);
        } while (Ticket::withTrashed()->where('ticket_number', $ticketNumber)->exists());

        return $ticketNumber;
    }

    private function extractTicketNumber(string $payload): string
    {
        return \App\Services\Tickets\TicketCheckIn::extractTicketNumber($payload);
    }

    /** @param \Illuminate\Support\Collection<int, Event> $managedEvents events this scanner is limited to (empty = all); a ticket of another event is simply "not found" */
    private function findScannedTicket(string $payload, $managedEvents): ?Ticket
    {
        return app(\App\Services\Tickets\TicketCheckIn::class)->find($payload, collect($managedEvents));
    }

    private function qrDataUri(Ticket $ticket): string
    {
        return \App\Support\QrImage::pngDataUri((string) ($ticket->qr_payload ?: $ticket->ticket_number)); // S3: drawn here, never by a third party
    }

    private function ensureScannerAccess(): void
    {
        $user = auth()->user();
        abort_unless($user, 403);

        $allowedByRole = method_exists($user, 'hasAnyRole')
            && $user->hasAnyRole(['admin', 'scanner', 'Admin', 'Scanner', 'Super Admin']);

        $allowedByPermission = method_exists($user, 'can')
            && ($user->can('tickets.update') || $user->can('scanner.access'));

        abort_unless($allowedByRole || $allowedByPermission, 403);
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

    /** Order Assignment: a ticket is reachable only through an order the user may see (404 otherwise). */
    private function guardAssignedTicket(Request $request, Ticket $ticket): void
    {
        // A guest-list ticket belongs to the person who added it (Super Admin sees all); it has no order to check.
        if ($ticket->source === 'guest_list') {
            abort_unless($ticket->isGuestVisibleTo($request->user()), 404);

            return;
        }

        if (! \App\Orders\OrderAccess::scoped($request->user())) {
            return;
        }

        $ticket->loadMissing('order');
        abort_unless($ticket->order && $ticket->order->isVisibleTo($request->user()), 404);
    }
}
