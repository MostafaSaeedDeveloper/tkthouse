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
 * Staff scanner endpoints for the app. Admission is decided ONLY by App\Services\Tickets\TicketCheckIn, the same engine
 * the website scanner uses (refunds, staff cancellations, duplicates, wrong event, row lock). Nothing is decided here
 * or on the device. Responses carry only what the door needs: no e-mail, phone or order details. The scanned value is
 * never written to application logs; the scan log stores the ticket number, as the website does for check-ins.
 */
class StaffScannerController extends Controller
{
    private const REJECTED_ACTIONS = [
        'status_update_rejected_duplicate', 'status_update_rejected_refunded', 'status_update_rejected_canceled',
        'status_update_rejected_wrong_event', 'lookup_rejected_refunded', 'lookup_rejected_canceled',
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
            ->where(fn ($q) => $q->where('action', 'status_update')->where('new_status', 'checked_in')->orWhereIn('action', self::REJECTED_ACTIONS))
            ->latest('id')->paginate($perPage);

        return $this->json([
            'event' => $this->event($event),
            'counts' => [
                'checked_in' => (int) ($counts['checked_in'] ?? 0),
                'remaining' => (int) ($counts['not_checked_in'] ?? 0),
                'canceled' => (int) ($counts['canceled'] ?? 0) - $refunded,
                'refunded' => $refunded,
                'rejected_scans' => ScanLog::query()->where('event_id', $event->id)->whereIn('action', self::REJECTED_ACTIONS)->count(),
            ],
            'recent' => collect($recent->items())->map(fn (ScanLog $log) => [
                'id' => $log->id,
                'at' => $log->scanned_at?->toIso8601String(),
                'result' => $this->resultForAction($log->action),
                'ticket_number' => $log->ticket_number,
                'by_me' => (int) $log->scanned_by_user_id === (int) $request->user()->id,
            ])->values(),
            'recent_meta' => ['page' => $recent->currentPage(), 'per_page' => $recent->perPage(), 'last_page' => $recent->lastPage(), 'total' => $recent->total()],
            'counted_at' => now()->toIso8601String(),
        ]);
    }

    public function scan(Request $request, Event $event): JsonResponse
    {
        $this->authorizeEvent($request, $event);
        $data = $request->validate([
            'code' => ['required', 'string', 'max:1000'],
            'source' => ['nullable', 'in:camera,manual'],
        ]);
        $user = $request->user();

        // Typed lookups are rate-limited per staff account (guessing numbers by hand); camera scans by the route throttle.
        if (($data['source'] ?? 'camera') === 'manual') {
            $key = 'staff-manual:'.$user->id;
            if (RateLimiter::tooManyAttempts($key, 30)) {
                return response()->json(['message' => 'Too many manual lookups. Please wait a moment.', 'code' => 'too_many_attempts'], 429)
                    ->header('Retry-After', (string) RateLimiter::availableIn($key))->header('Cache-Control', 'no-store');
            }
            RateLimiter::hit($key, 60);
        }

        $context = ['ip' => $request->ip(), 'user_agent' => 'app: '.$request->userAgent(), 'event' => $event];
        $ticket = $this->checkIn->find($data['code'], $this->access->lookupScope($user));

        if (! $ticket) {
            $number = TicketCheckIn::extractTicketNumber(trim($data['code']));
            $this->checkIn->log(null, 'lookup_failed', null, null, $user, $context + [
                'payload' => null, // the scanned value is not stored for unknown codes
                'ticket_number' => preg_match('/^\d{8,20}$/', $number) ? $number : null,
            ]);

            return $this->json(['result' => TicketCheckIn::NOT_FOUND, 'admitted' => false, 'ticket' => null]);
        }

        $outcome = $this->checkIn->admit($ticket, $user, $context + ['payload' => $ticket->ticket_number]);
        $ticket = $outcome['ticket'];

        if ($outcome['result'] === TicketCheckIn::WRONG_EVENT) {
            // Another event's ticket: say which event, nothing about the person.
            return $this->json(['result' => TicketCheckIn::WRONG_EVENT, 'admitted' => false, 'ticket' => [
                'ticket_number' => $ticket->ticket_number, 'event_name' => $ticket->eventLabel(),
            ]]);
        }

        return $this->json([
            'result' => $outcome['result'],
            'admitted' => $outcome['result'] === TicketCheckIn::ADMITTED,
            'ticket' => [
                'ticket_number' => $ticket->ticket_number,
                'holder_name' => $ticket->holder_name,
                'ticket_type' => $ticket->guestTypeLabel() ?? $ticket->ticketTypeLabel(),
                'event_name' => $ticket->eventLabel(),
                'status' => $ticket->isRefundCanceled() ? 'refunded' : $ticket->status,
                'checked_in_at' => $ticket->checked_in_at?->toIso8601String(),
                'refund_note' => $ticket->isRefundCanceled() ? $ticket->refundCancellationText() : null,
            ],
        ]);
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
            'status_update_rejected_wrong_event' => TicketCheckIn::WRONG_EVENT,
            default => 'other',
        };
    }

    private function json(array $data): JsonResponse
    {
        return response()->json(['data' => $data])->header('Cache-Control', 'no-store');
    }
}
