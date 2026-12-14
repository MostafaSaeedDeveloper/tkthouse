<?php

namespace App\Http\Controllers\Api\V1\Staff;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\ScanLog;
use App\Models\Ticket;
use App\Services\Mobile\StaffScannerAccess;
use App\Services\Tickets\TicketCheckIn;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Staff scanner endpoints for the app. Same two-step workflow as the website scanner: lookup (shows the ticket, changes
 * nothing), then an explicit "Check in" by the staff member. Admission is decided ONLY by
 * App\Services\Tickets\TicketCheckIn, the engine the website scanner uses (refunds, staff cancellations, duplicates,
 * wrong event, row lock). Nothing is decided on the device. There is no check-out and no check-in reset. Responses carry only what the door needs: no e-mail, phone or order details. The scanned value is
 * never written to application logs; the scan log stores the ticket number, as the website does for check-ins.
 */
class StaffScannerController extends Controller
{
    /** Lookup result: a valid ticket for this event that is not checked in yet; staff may press "Check in". */
    public const READY = 'ready';

    private const REJECTED_ACTIONS = [
        'status_update_rejected_duplicate', 'status_update_rejected_refunded', 'status_update_rejected_canceled',
        'status_update_rejected_wrong_event', 'lookup_rejected_refunded', 'lookup_rejected_canceled', 'lookup_rejected_wrong_event',
    ];

    public function __construct(private readonly StaffScannerAccess $access, private readonly TicketCheckIn $checkIn)
    {
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        return $this->json([
            'name' => $user->name,
            'events' => $this->access->events($user)->map(fn (Event $e) => $this->event($e))->values(),
            'token_expires_at' => $user->currentAccessToken()?->expires_at?->toIso8601String(),
        ]);
    }

    public function summary(Request $request, Event $event): JsonResponse
    {
        $this->authorizeEvent($request, $event);

        $tickets = Ticket::query();
        TicketCheckIn::scopeToEvents($tickets, collect([$event]));
        $counts = (clone $tickets)->selectRaw('status, COUNT(*) as c')->groupBy('status')->pluck('c', 'status');
        $refunded = (clone $tickets)->where('status', 'canceled')
            ->where(fn ($q) => $q->where('cancellation_source', Ticket::SOURCE_REFUND)->orWhereNotNull('canceled_by_refund_id'))->count();

        $perPage = min(50, max(1, (int) $request->query('per_page', 20)));
        $recent = ScanLog::query()->where('event_id', $event->id)
            ->where(fn ($q) => $q->where('action', 'status_update')->where('new_status', 'checked_in')->orWhereIn('action', self::REJECTED_ACTIONS)
                ->orWhere(fn ($dup) => $this->duplicateLookups($dup)))
            ->latest('id')->paginate($perPage);

        return $this->json([
            'event' => $this->event($event),
            'counts' => [
                'checked_in' => (int) ($counts['checked_in'] ?? 0),
                'remaining' => (int) ($counts['not_checked_in'] ?? 0),
                'canceled' => (int) ($counts['canceled'] ?? 0) - $refunded,
                'refunded' => $refunded,
                'rejected_scans' => ScanLog::query()->where('event_id', $event->id)
                    ->where(fn ($q) => $q->whereIn('action', self::REJECTED_ACTIONS)->orWhere(fn ($dup) => $this->duplicateLookups($dup)))->count(),
            ],
            'recent' => collect($recent->items())->map(fn (ScanLog $log) => [
                'id' => $log->id,
                'at' => $log->scanned_at?->toIso8601String(),
                'result' => $log->action === 'lookup_success' ? TicketCheckIn::ALREADY_CHECKED_IN : $this->resultForAction($log->action),
                'ticket_number' => $log->ticket_number,
                'by_me' => (int) $log->scanned_by_user_id === (int) $request->user()->id,
            ])->values(),
            'recent_meta' => ['page' => $recent->currentPage(), 'per_page' => $recent->perPage(), 'last_page' => $recent->lastPage(), 'total' => $recent->total()],
            'counted_at' => now()->toIso8601String(),
        ]);
    }

    /**
     * Step 1 of the approved scanner workflow (the same as the website scanner): read the code and show the ticket.
     * Changes nothing. Refused tickets (refunded, canceled, already checked in, another event, unknown) are reported
     * here, so staff never see a Check-in button for them. Logged with the website's lookup actions.
     */
    public function lookup(Request $request, Event $event): JsonResponse
    {
        $this->authorizeEvent($request, $event);
        $data = $this->validateCode($request);
        if ($limited = $this->manualLimit($request, $data)) {
            return $limited;
        }
        $user = $request->user();
        $context = $this->context($request, $event);

        $ticket = $this->checkIn->find($data['code'], $this->access->lookupScope($user));
        if (! $ticket) {
            return $this->notFound($data['code'], $user, $context);
        }

        if (! TicketCheckIn::belongsToEvent($ticket, $event)) {
            $this->checkIn->log($ticket, 'lookup_rejected_wrong_event', $ticket->status, $ticket->status, $user, $context + ['payload' => $ticket->ticket_number]);

            return $this->wrongEvent($ticket);
        }

        [$result, $action] = match (true) {
            $ticket->isRefundCanceled() => [TicketCheckIn::REFUNDED, 'lookup_rejected_refunded'],
            $ticket->status === 'canceled' => [TicketCheckIn::CANCELED, 'lookup_rejected_canceled'],
            $ticket->status === 'checked_in' => [TicketCheckIn::ALREADY_CHECKED_IN, 'lookup_success'],
            default => [self::READY, 'lookup_success'],
        };
        $this->checkIn->log($ticket, $action, $ticket->status, $ticket->status, $user, $context + ['payload' => $ticket->ticket_number]);

        return $this->json(['result' => $result, 'admitted' => false, 'can_check_in' => $result === self::READY, 'ticket' => $this->ticket($ticket)]);
    }

    /**
     * Step 2: the staff member pressed "Check in" for the ticket shown in step 1. The same code is sent again and the
     * ticket is found again under the same rules (scope, strict secure-QR mode), then TicketCheckIn::admit() decides
     * under a row lock — so a second device, a cancellation or a refund in between is refused, never admitted twice.
     */
    public function checkIn(Request $request, Event $event): JsonResponse
    {
        $this->authorizeEvent($request, $event);
        $data = $this->validateCode($request);
        $user = $request->user();
        $context = $this->context($request, $event);

        $ticket = $this->checkIn->find($data['code'], $this->access->lookupScope($user));
        if (! $ticket) {
            return $this->notFound($data['code'], $user, $context);
        }

        $outcome = $this->checkIn->admit($ticket, $user, $context + ['payload' => $ticket->ticket_number]);
        $ticket = $outcome['ticket'];
        if ($outcome['result'] === TicketCheckIn::WRONG_EVENT) {
            return $this->wrongEvent($ticket);
        }

        return $this->json([
            'result' => $outcome['result'],
            'admitted' => $outcome['result'] === TicketCheckIn::ADMITTED,
            'can_check_in' => false,
            'ticket' => $this->ticket($ticket),
        ]);
    }

    /** @return array{code: string, source?: string} */
    private function validateCode(Request $request): array
    {
        return $request->validate([
            'code' => ['required', 'string', 'max:1000'],
            'source' => ['nullable', 'in:camera,manual'],
        ]);
    }

    /** Typed lookups are rate-limited per staff account (guessing numbers by hand); camera scans by the route throttle. */
    private function manualLimit(Request $request, array $data): ?JsonResponse
    {
        if (($data['source'] ?? 'camera') !== 'manual') {
            return null;
        }
        $key = 'staff-manual:'.$request->user()->id;
        if (RateLimiter::tooManyAttempts($key, 30)) {
            return response()->json(['message' => 'Too many manual lookups. Please wait a moment.', 'code' => 'too_many_attempts'], 429)
                ->header('Retry-After', (string) RateLimiter::availableIn($key))->header('Cache-Control', 'no-store');
        }
        RateLimiter::hit($key, 60);

        return null;
    }

    private function context(Request $request, Event $event): array
    {
        return ['ip' => $request->ip(), 'user_agent' => 'app: '.$request->userAgent(), 'event' => $event];
    }

    private function notFound(string $code, $user, array $context): JsonResponse
    {
        $number = TicketCheckIn::extractTicketNumber(trim($code));
        $this->checkIn->log(null, 'lookup_failed', null, null, $user, $context + [
            'payload' => null, // the scanned value is not stored for unknown codes
            'ticket_number' => preg_match('/^\d{8,20}$/', $number) ? $number : null,
        ]);

        return $this->json(['result' => TicketCheckIn::NOT_FOUND, 'admitted' => false, 'can_check_in' => false, 'ticket' => null]);
    }

    /** Another event's ticket: say which event, nothing about the person. */
    private function wrongEvent(Ticket $ticket): JsonResponse
    {
        return $this->json(['result' => TicketCheckIn::WRONG_EVENT, 'admitted' => false, 'can_check_in' => false, 'ticket' => [
            'ticket_number' => $ticket->ticket_number, 'event_name' => $ticket->eventLabel(),
        ]]);
    }

    /** What the door needs: no e-mail, phone or order data. */
    private function ticket(Ticket $ticket): array
    {
        return [
            'ticket_number' => $ticket->ticket_number,
            'holder_name' => $ticket->holder_name,
            'ticket_type' => $ticket->guestTypeLabel() ?? $ticket->ticketTypeLabel(),
            'event_name' => $ticket->eventLabel(),
            'status' => $ticket->isRefundCanceled() ? 'refunded' : $ticket->status,
            'checked_in_at' => $ticket->checked_in_at?->toIso8601String(),
            'refund_note' => $ticket->isRefundCanceled() ? $ticket->refundCancellationText() : null,
        ];
    }

    private function authorizeEvent(Request $request, Event $event): void
    {
        if (! $this->access->mayScanFor($request->user(), $event)) {
            abort(response()->json(['message' => 'You may not scan for this event.', 'code' => 'event_not_permitted'], 403)->header('Cache-Control', 'no-store'));
        }
    }

    private function event(Event $e): array
    {
        return [
            'id' => $e->id,
            'name' => $e->name,
            'date' => $e->event_date?->toDateString(),
            'time' => $e->event_time ? substr((string) $e->event_time, 0, 5) : null,
            'location' => $e->location,
        ];
    }

    private function resultForAction(?string $action): string
    {
        return match ($action) {
            'status_update' => TicketCheckIn::ADMITTED,
            'status_update_rejected_duplicate' => TicketCheckIn::ALREADY_CHECKED_IN,
            'status_update_rejected_refunded', 'lookup_rejected_refunded' => TicketCheckIn::REFUNDED,
            'status_update_rejected_canceled', 'lookup_rejected_canceled' => TicketCheckIn::CANCELED,
            'status_update_rejected_wrong_event', 'lookup_rejected_wrong_event' => TicketCheckIn::WRONG_EVENT,
            default => 'other',
        };
    }

    /** A lookup of a ticket that was already checked in (logged as "lookup_success", as on the website) is a refused entry. */
    private function duplicateLookups($query): void
    {
        $query->where('action', 'lookup_success')->where('previous_status', 'checked_in');
    }

    private function json(array $data): JsonResponse
    {
        return response()->json(['data' => $data])->header('Cache-Control', 'no-store');
    }
}
