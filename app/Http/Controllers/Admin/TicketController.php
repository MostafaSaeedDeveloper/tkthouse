<?php

namespace App\Http\Controllers\Admin;

use App\Mail\AdminTicketIssuedMail;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\IssuedTicket;
use App\Models\Ticket;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Models\ScanLog;
use App\Services\UltramsgWhatsappService;
use App\Support\SystemSettings;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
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
        $this->applyScannerLocale($request);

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

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'message' => 'Ticket found.',
                'attendance' => app(\App\Services\ScannerAttendance::class)->toArray($ticket),
                'html' => view('admin.tickets.partials.scanner-result', ['ticket' => $ticket])->render(),
            ]);
        }

        return view('admin.tickets.scanner', ['ticket' => $ticket, 'lastCode' => $payload]);
    }

    public function scannerLookup(Request $request)
    {
        $this->ensureScannerAccess();
        $this->applyScannerLocale($request);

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
                'attendance' => app(\App\Services\ScannerAttendance::class)->toArray($ticket),
                'html' => view('admin.tickets.partials.scanner-result', ['ticket' => $ticket])->render(),
            ]);
        }

        return view('admin.tickets.scanner', ['ticket' => $ticket, 'lastCode' => $payload]);
    }

    public function scannerStatus(Request $request, Ticket $ticket)
    {
        $this->abortIfTicketOutsideManagedEvent($request, $ticket);

        $this->ensureScannerAccess();

        $data = $request->validate([
            'status' => ['required', 'in:not_checked_in,checked_in,canceled'],
        ]);

        if ($ticket->isRefundCanceled()) {
            // No status can be set on a refunded ticket: not check-in, not "not checked in". The attempt is recorded.
            $this->logRefundRejection($request, $ticket, (string) $ticket->ticket_number, 'status_update_rejected_refunded');

            return $this->scannerActionResponse($request, $ticket, false, 'REFUNDED / CANCELED — '.$ticket->refundCancellationText().'. Entry is not allowed.', 409);
        }

        $previousStatus = $ticket->status;
        $attendance = app(\App\Services\ScannerAttendance::class);

        // Check-in is atomic: the row is locked and re-read, so two scanners (or a double tap) cannot both admit the same ticket.
        // Outcome: ok | duplicate | canceled (invalid ticket) | reentry (checked out, re-entry switched off).
        $outcome = DB::transaction(function () use ($ticket, $data, &$previousStatus, $attendance) {
            $current = Ticket::query()->whereKey($ticket->id)->lockForUpdate()->first();

            if ($data['status'] === 'checked_in') {
                if ($current->status === 'checked_in') {
                    $ticket->setRawAttributes($current->getAttributes(), true);

                    return 'duplicate';
                }
                if ($current->status === 'canceled') {
                    return 'canceled'; // check-out / re-entry never makes a canceled ticket valid again
                }
                if (! $attendance->reentryAllowed() && ($attendance->summary($current)['state'] === \App\Services\ScannerAttendance::CHECKED_OUT)) {
                    return 'reentry';
                }
            }

            $previousStatus = $current->status;
            $current->update([
                'status' => $data['status'],
                'checked_in_at' => $data['status'] === 'checked_in' ? now() : null,
                'canceled_at' => $data['status'] === 'canceled' ? now() : null,
            ]);
            $ticket->setRawAttributes($current->getAttributes(), true);

            return 'ok';
        });
        $alreadyCheckedIn = $outcome === 'duplicate';

        if (in_array($outcome, ['canceled', 'reentry'], true)) {
            $this->logRefundRejection($request, $ticket, (string) $ticket->ticket_number, $outcome === 'canceled' ? 'check_in_rejected_canceled' : 'check_in_rejected_reentry');
            $this->applyScannerLocale($request);

            return $this->scannerActionResponse($request, $ticket, false, __($outcome === 'canceled' ? 'scanner.canceled_denied' : 'scanner.reentry_denied'), 409);
        }

        if ($alreadyCheckedIn) {
            ScanLog::create([
                'ticket_id' => $ticket->id,
                'event_id' => $ticket->event_id,
                'event_name' => $ticket->eventLabel(),
                'ticket_number' => $ticket->ticket_number,
                'action' => 'status_update_rejected_duplicate',
                'previous_status' => 'checked_in',
                'new_status' => 'checked_in',
                'payload' => $ticket->ticket_number,
                'scanned_by_user_id' => auth()->id(),
                'scanner_name' => auth()->user()?->name,
                'ip_address' => $request->ip(),
                'user_agent' => (string) $request->userAgent(),
                'scanned_at' => now(),
            ]);

            $when = $ticket->checked_in_at?->format('d M Y, H:i');

            return $this->scannerActionResponse($request, $ticket, false, 'ALREADY CHECKED IN'.($when ? ' at '.$when : '').'. Entry is not allowed twice.', 409);
        }

        ScanLog::create([
            'ticket_id' => $ticket->id,
            'event_id' => $ticket->event_id,
            'event_name' => $ticket->eventLabel(),
            'ticket_number' => $ticket->ticket_number,
            'action' => 'status_update',
            'previous_status' => $previousStatus,
            'new_status' => $data['status'],
            'payload' => $ticket->ticket_number,
            'scanned_by_user_id' => auth()->id(),
            'scanner_name' => auth()->user()?->name,
            'ip_address' => $request->ip(),
            'user_agent' => (string) $request->userAgent(),
            'scanned_at' => now(),
        ]);

        return $this->scannerActionResponse($request, $ticket, true, 'Ticket status updated successfully.');
    }

    /**
     * Check-out: the ticket leaves the venue. Same rules for the web scanner and the mobile app. Atomic (row lock + re-read), so a double tap or two
     * scanners record exactly one check-out; a ticket that is not currently inside is refused and audited without touching its history.
     * It never changes validity: a canceled / refunded ticket is not "reactivated" and not altered.
     */
    public function scannerCheckOut(Request $request, Ticket $ticket)
    {
        $this->abortIfTicketOutsideManagedEvent($request, $ticket);
        $this->ensureScannerAccess();
        $this->applyScannerLocale($request);

        if ($ticket->isRefundCanceled()) {
            $this->logRefundRejection($request, $ticket, (string) $ticket->ticket_number, 'check_out_rejected_refunded');

            return $this->scannerActionResponse($request, $ticket, false, 'REFUNDED / CANCELED — '.$ticket->refundCancellationText().'.', 409);
        }

        $done = DB::transaction(function () use ($ticket) {
            $current = Ticket::query()->whereKey($ticket->id)->lockForUpdate()->first();
            $ticket->setRawAttributes($current->getAttributes(), true);
            if ($current->status !== 'checked_in') {
                return false;
            }
            // checked_in_at is kept (when the person entered); only the status moves. The check-out time lives in the scan log.
            $current->update(['status' => 'not_checked_in']);
            $ticket->setRawAttributes($current->getAttributes(), true);

            ScanLog::create([
                'ticket_id' => $current->id, 'event_id' => $current->event_id, 'event_name' => $current->eventLabel(), 'ticket_number' => $current->ticket_number,
                'action' => \App\Services\ScannerAttendance::ACTION_CHECK_OUT, 'previous_status' => 'checked_in', 'new_status' => 'not_checked_in', 'payload' => $current->ticket_number,
                'scanned_by_user_id' => auth()->id(), 'scanner_name' => auth()->user()?->name, 'ip_address' => request()->ip(), 'user_agent' => (string) request()->userAgent(), 'scanned_at' => now(),
            ]);

            return true;
        });

        if (! $done) {
            $this->logRefundRejection($request, $ticket, (string) $ticket->ticket_number, 'check_out_rejected_not_inside');

            return $this->scannerActionResponse($request, $ticket, false, __('scanner.not_inside'), 409);
        }

        return $this->scannerActionResponse($request, $ticket, true, __('scanner.checked_out_ok'));
    }

    /** Web: back to the scan result with a flash message. Mobile / AJAX (Accept: application/json): the same outcome as JSON, with the refreshed result and attendance. */
    private function scannerActionResponse(Request $request, Ticket $ticket, bool $ok, string $message, int $failStatus = 409)
    {
        if ($request->expectsJson()) {
            $ticket = $ticket->fresh(['order']);

            return response()->json([
                'ok' => $ok, 'message' => $message, 'ticket_number' => $ticket->ticket_number,
                'attendance' => app(\App\Services\ScannerAttendance::class)->toArray($ticket),
                'html' => view('admin.tickets.partials.scanner-result', ['ticket' => $ticket])->render(),
            ], $ok ? 200 : $failStatus);
        }

        return redirect()->route('admin.tickets.scanner', ['code' => $ticket->ticket_number])->with($ok ? 'success' : 'error', $message);
    }

    /** The app and the web scanner pick Arabic or English per request (?lang=ar|en or Accept-Language); everything else keeps the site locale. */
    private function applyScannerLocale(Request $request): void
    {
        $lang = strtolower((string) ($request->input('lang') ?: substr((string) $request->header('Accept-Language'), 0, 2)));
        if (in_array($lang, ['ar', 'en'], true)) {
            app()->setLocale($lang);
        }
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
                'attendance' => app(\App\Services\ScannerAttendance::class)->toArray($ticket),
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
        if ($events->isEmpty()) {
            return;
        }

        $query->where(function (Builder $scope) use ($events) {
            $scope->whereIn('event_id', $events->pluck('id')->all())
                ->orWhere(function (Builder $legacy) use ($events) {
                    $legacy->whereNull('event_id')->where(function (Builder $names) use ($events) {
                        foreach ($events->pluck('name') as $name) {
                            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], (string) $name);
                            $names->orWhere('name', $name)->orWhereRaw("name LIKE ? ESCAPE '!'", [$escaped.' - %']);
                        }
                    });
                });
        });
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
        if (preg_match('/\d{8,}/', $payload, $matches) === 1) {
            return $matches[0];
        }

        return $payload;
    }

    /** @param \Illuminate\Support\Collection<int, Event> $managedEvents events this scanner is limited to (empty = all); a ticket of another event is simply "not found" */
    private function findScannedTicket(string $payload, $managedEvents): ?Ticket
    {
        $ticketNumber = $this->extractTicketNumber($payload);

        $ticketQuery = Ticket::query()
            ->with('order')
            ->where(function (Builder $query) use ($payload, $ticketNumber) {
                $query->where('ticket_number', $ticketNumber)
                    ->orWhere('qr_payload', $payload)
                    ->orWhere('ticket_number', $payload);
            });

        $this->applyManagedEventScopeToTicketsQuery($ticketQuery, $managedEvents);

        return $ticketQuery->first();
    }

    private function qrDataUri(Ticket $ticket): string
    {
        $payload = $ticket->qr_payload ?: $ticket->ticket_number;
        $url = 'https://api.qrserver.com/v1/create-qr-code/?size=260x260&data='.urlencode((string) $payload);

        try {
            $response = Http::timeout(15)->get($url);
            if ($response->successful()) {
                return 'data:image/png;base64,'.base64_encode($response->body());
            }
        } catch (\Throwable) {
            // Ignore and fallback to URL
        }

        return $url;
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
