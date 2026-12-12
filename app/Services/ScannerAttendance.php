<?php

namespace App\Services;

use App\Models\ScanLog;
use App\Models\Ticket;
use Illuminate\Support\Collection;

/**
 * Attendance view of one ticket, derived from the ticket row plus its existing ScanLog records (nothing is stored twice, nothing is invented).
 *
 *  - A recorded Check-in  : status_update   with new_status = checked_in (previous status was not checked_in)
 *  - A recorded Check-out : check_out       (new action), or a legacy status_update checked_in -> not_checked_in
 *  - Rejections / lookups / cancellations are different actions and never appear as history.
 * Ticket VALIDITY (canceled / refunded) is reported separately from ATTENDANCE (inside / out / never entered).
 */
class ScannerAttendance
{
    public const ACTION_CHECK_OUT = 'check_out';

    public const NOT_CHECKED_IN = 'not_checked_in';
    public const INSIDE = 'inside';
    public const CHECKED_OUT = 'checked_out';
    public const CANCELED = 'canceled';

    /** @return Collection<int, array{action: string, at: \Illuminate\Support\Carbon, staff: ?string, event: ?string}> newest first */
    public function history(Ticket $ticket): Collection
    {
        return ScanLog::query()->where('ticket_id', $ticket->id)->whereIn('action', ['status_update', self::ACTION_CHECK_OUT])
            ->orderByDesc('scanned_at')->orderByDesc('id')->with('scannerUser:id,name')->limit(500)->get()
            ->map(function (ScanLog $log) {
                $action = match (true) {
                    $log->action === self::ACTION_CHECK_OUT => 'check_out',
                    $log->new_status === 'checked_in' && $log->previous_status !== 'checked_in' => 'check_in',
                    $log->previous_status === 'checked_in' && $log->new_status === 'not_checked_in' => 'check_out', // legacy undo = leaving
                    default => null,
                };

                return $action === null ? null : [
                    'action' => $action, 'at' => $log->scanned_at, 'staff' => $log->scanner_name ?: $log->scannerUser?->name, 'event' => $log->event_name,
                ];
            })->filter()->values();
    }

    /** @return array{state: string, valid: bool, last_check_in: ?\Illuminate\Support\Carbon, last_check_out: ?\Illuminate\Support\Carbon, history: Collection, can_check_in: bool, can_check_out: bool, reentry: bool} */
    public function summary(Ticket $ticket): array
    {
        $history = $this->history($ticket);
        $lastIn = $history->firstWhere('action', 'check_in')['at'] ?? null;
        $lastOut = $history->firstWhere('action', 'check_out')['at'] ?? null;
        $invalid = $ticket->isRefundCanceled() || $ticket->status === 'canceled';

        $state = match (true) {
            $invalid => self::CANCELED,
            $ticket->status === 'checked_in' => self::INSIDE,
            ($history->first()['action'] ?? null) === 'check_out' => self::CHECKED_OUT,
            default => self::NOT_CHECKED_IN,
        };

        // A legacy ticket checked in before logs existed has a checked_in_at but no log: show that time, but never add a fake entry.
        $lastIn ??= $ticket->checked_in_at;

        return [
            'state' => $state, 'valid' => ! $invalid, 'last_check_in' => $lastIn, 'last_check_out' => $lastOut, 'history' => $history,
            'can_check_in' => ! $invalid && $ticket->status !== 'checked_in' && ($state !== self::CHECKED_OUT || $this->reentryAllowed()),
            'can_check_out' => ! $invalid && $ticket->status === 'checked_in',
            'reentry' => $this->reentryAllowed(),
        ];
    }

    /** Re-entry after a Check-out (SCANNER_ALLOW_REENTRY, default on). */
    public function reentryAllowed(): bool
    {
        return (bool) config('scanner.allow_reentry', true);
    }

    /** JSON-safe form of the summary, shared by the web scanner and the mobile app. */
    public function toArray(Ticket $ticket): array
    {
        $s = $this->summary($ticket);
        $iso = fn ($d) => $d?->toIso8601String();

        return [
            'state' => $s['state'], 'valid' => $s['valid'], 'can_check_in' => $s['can_check_in'], 'can_check_out' => $s['can_check_out'],
            'last_check_in' => $iso($s['last_check_in']), 'last_check_out' => $iso($s['last_check_out']),
            'history' => $s['history']->map(fn ($h) => ['action' => $h['action'], 'at' => $iso($h['at']), 'staff' => $h['staff'], 'event' => $h['event']])->all(),
        ];
    }
}
