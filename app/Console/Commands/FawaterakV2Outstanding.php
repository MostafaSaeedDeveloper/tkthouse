<?php

namespace App\Console\Commands;

use App\Models\PaymentAttempt;
use App\Services\Payments\PaymentService;
use Illuminate\Console\Command;

/**
 * Cut-over report for Fawaterk API v2 (retired 1 Jan 2027). Lists every v2 attempt that is not final so each one can be settled or
 * deliberately closed BEFORE the retirement date. Read-only unless --settle is given; --settle only asks Fawaterk (v2 inquiry, with the
 * attempt's own account) and applies the normal settlement rules: nothing is ever marked paid without that authoritative answer.
 */
class FawaterakV2Outstanding extends Command
{
    protected $signature = 'fawaterak:v2-outstanding {--settle : re-check each open v2 attempt with Fawaterk now} {--days=30 : only attempts newer than this many days}';

    protected $description = 'Report (and optionally re-verify) Fawaterk API v2 payment attempts that are still open, ahead of the v2 retirement date.';

    public function handle(PaymentService $payments): int
    {
        $since = now()->subDays(max(1, (int) $this->option('days')));
        $open = PaymentAttempt::query()->where('provider', 'fawaterak')->where(fn ($q) => $q->whereNull('api_version')->orWhere('api_version', 'v2'))
            ->where('status', PaymentAttempt::INITIATED)->where('created_at', '>=', $since)->with('order')->orderBy('id')->get();

        $this->info('Open Fawaterk v2 attempts: '.$open->count().' (created since '.$since->toDateString().')');
        $still = 0;
        foreach ($open as $a) {
            $line = sprintf('#%d  %s  order %s  %s EGP  created %s', $a->id, $a->internal_reference, $a->order?->order_number ?? '?', $a->amount, $a->created_at->toDateTimeString());
            if ($this->option('settle')) {
                $outcome = $payments->refreshAttempt($a->fresh());
                $line .= '  -> '.$outcome;
                $still += $outcome === PaymentService::OUTCOME_PENDING ? 1 : 0;
            }
            $this->line($line);
        }

        $paid = PaymentAttempt::query()->where('provider', 'fawaterak')->where(fn ($q) => $q->whereNull('api_version')->orWhere('api_version', 'v2'))->where('status', PaymentAttempt::PAID)->count();
        $this->line("Historical paid v2 attempts (preserved, never re-verified through v3): {$paid}");
        if ($this->option('settle') && $still > 0) {
            $this->warn("{$still} attempt(s) are still unpaid at Fawaterk. Before the retirement date either let them lapse (the order expires) or check each one in the Fawaterk dashboard.");
        }

        return self::SUCCESS;
    }
}
