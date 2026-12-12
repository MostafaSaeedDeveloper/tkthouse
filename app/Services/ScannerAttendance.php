<?php

namespace App\Services;

use App\Models\ScanLog;
use App\Models\Ticket;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Entry state of one ticket, derived from the ticket row plus its existing ScanLog records (nothing is stored twice, nothing is invented).
 *
 * "Check-out" in TKT House is an ADMINISTRATIVE CHECK-IN RESET performed by staff so the same ticket can be checked in again on another day.
 * It does NOT mean the customer left the venue. Audit action: `check_in_reset`. (`check_out` is the name used earlier in development; those
 * records are read with the same meaning and are never rewritten.)
 *
 * History entries (newest first), by ScanLog:
 *  - check_in      status_update with new_status = checked_in (previous status was not checked_in)
 *  - reset         check_in_reset (or the earlier `check_out`)
 *  - status_update an old status_update checked_in -> not_checked_in: the reason was never recorded, so it is shown as "Status Updated"
 * Lookups, rejected scans, duplicates and cancellations are different actions and never appear as history.
 * Validity (canceled / refunded) is reported separately from the entry state.
 */
class ScannerAttendance
{
    public const ACTION_RESET = 'check_in_reset';

    /** The name the reset had before this action existed; still read as a reset. */
    public const ACTION_RESET_LEGACY = 'check_out';

    public const READY = 'ready';          // Ready for Check-in
    public const INSIDE = 'inside';        // Already Checked In
    public const CANCELED = 'canceled';    // Entry Denied (canceled / refunded)

    /** @return Collection<int, array{action: string, at: Carbon, staff: ?string, event: ?string}> newest first */
    public function history(Ticket $ticket): Collection
    {
        return ScanLog::query()->where('ticket_id', $ticket->id)->whereIn('action', ['status_update', self::ACTION_RESET, self::ACTION_RESET_LEGACY])
            ->orderByDesc('scanned_at')->orderByDesc('id')->with('scannerUser:id,name')->limit(500)->get()
            ->map(function (ScanLog $log) {
                $action = match (true) {
                    in_array($log->action, [self::ACTION_RESET, self::ACTION_RESET_LEGACY], true) => 'reset',
                    $log->new_status === 'checked_in' && $log->previous_status !== 'checked_in' => 'check_in',
                    $log->previous_status === 'checked_in' && $log->new_status === 'not_checked_in' => 'status_update', // ambiguous: not claimed to be an exit
                    default => null,
                };

                return $action === null ? null : [
                    'action' => $action, 'at' => $log->scanned_at, 'staff' => $log->scanner_name ?: $log->scannerUser?->name, 'event' => $log->event_name,
                ];
            })->filter()->values();
    }

    /** @return array{state: string, valid: bool, last_check_in: ?Carbon, last_check_in_by: ?string, last_reset: ?Carbon, total_check_ins: ?int, history: Collection, can_check_in: bool, can_check_out: bool} */
    public function summary(Ticket $ticket): array
    {
        $history = $this->history($ticket);
        $lastIn = $history->firstWhere('action', 'check_in');
        $invalid = $ticket->isRefundCanceled() || $ticket->status === 'canceled';

        $state = match (true) {
            $invalid => self::CANCELED,
            $ticket->status === 'checked_in' => self::INSIDE,
            default => self::READY,
        };

        $checkIns = $history->where('action', 'check_in')->count();

        return [
            'state' => $state, 'valid' => ! $invalid,
            // A legacy ticket checked in before logs existed still has checked_in_at: shown as the last check-in, never as a fake history row.
            'last_check_in' => $lastIn['at'] ?? $ticket->checked_in_at, 'last_check_in_by' => $lastIn['staff'] ?? null,
            'last_reset' => $history->firstWhere('action', 'reset')['at'] ?? null,
            // Only when it is reliable: a legacy check-in with no log makes the count unknowable.
            'total_check_ins' => ($checkIns === 0 && $ticket->checked_in_at !== null) ? null : $checkIns,
            'history' => $history,
            'can_check_in' => ! $invalid && $ticket->status !== 'checked_in',
            'can_check_out' => ! $invalid && $ticket->status === 'checked_in',
        ];
    }

    /** Display in the event's timezone (TKT House events carry no timezone of their own: the application's, Africa/Cairo), never the device's. */
    public static function display(?Carbon $d): ?string
    {
        return $d?->copy()->timezone(config('app.timezone'))->format('j M Y, g:i A');
    }

    /** JSON-safe form of the summary, shared by the web scanner and the mobile app. Times are ISO-8601 with the event offset. */
    public function toArray(Ticket $ticket): array
    {
        $s = $this->summary($ticket);
        $iso = fn (?Carbon $d) => $d?->copy()->timezone(config('app.timezone'))->toIso8601String();

        return [
            'state' => $s['state'], 'valid' => $s['valid'], 'can_check_in' => $s['can_check_in'], 'can_check_out' => $s['can_check_out'],
            'timezone' => config('app.timezone'),
            'last_check_in' => $iso($s['last_check_in']), 'last_check_in_by' => $s['last_check_in_by'], 'last_check_out' => $iso($s['last_reset']),
            'total_check_ins' => $s['total_check_ins'],
            // action: check_in | reset (shown as "Check-out (Reset)") | status_update (shown as "Status Updated")
            'history' => $s['history']->map(fn ($h) => ['action' => $h['action'], 'at' => $iso($h['at']), 'staff' => $h['staff'], 'event' => $h['event']])->all(),
        ];
    }
}
