<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Models\WebhookEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Monitoring for the Fawaterk v2 -> v3 rollout: checkout failures, rejected/unmatched callbacks, stuck pending payments and paid orders
 * without tickets, per API version. Read-only. Exit code 1 (and a log warning) when a threshold is crossed, so a scheduler / uptime
 * monitor can alert on it.
 */
class FawaterakHealth extends Command
{
    protected $signature = 'fawaterak:health {--hours=24 : look-back window} {--max-failure-rate=30 : % failed of v3 attempts that triggers an alert} {--stuck-minutes=45 : an open attempt older than this counts as stuck}';

    protected $description = 'Fawaterk payment health per API version: checkout failures, callbacks, pending transactions, ticket issuance.';

    public function handle(): int
    {
        $since = now()->subHours(max(1, (int) $this->option('hours')));
        $alerts = [];

        foreach (['v2', 'v3'] as $version) {
            $q = fn () => PaymentAttempt::query()->where('provider', 'fawaterak')->where('created_at', '>=', $since)
                ->when($version === 'v3', fn ($w) => $w->where('api_version', 'v3'), fn ($w) => $w->where(fn ($x) => $x->whereNull('api_version')->orWhere('api_version', 'v2')));
            $total = $q()->count();
            $failed = $q()->where('status', PaymentAttempt::FAILED)->count();
            $paid = $q()->where('status', PaymentAttempt::PAID)->count();
            $stuck = $q()->where('status', PaymentAttempt::INITIATED)->where('created_at', '<=', now()->subMinutes((int) $this->option('stuck-minutes')))->count();
            $noTickets = Order::query()->whereIn('id', $q()->where('status', PaymentAttempt::PAID)->pluck('order_id'))->where('status', 'paid')->whereNull('tickets_generated_at')->count();
            $rate = $total > 0 ? round($failed * 100 / $total, 1) : 0.0;

            $this->line(sprintf('%s: attempts %d | paid %d | failed %d (%.1f%%) | open > %d min: %d | paid orders without tickets: %d', $version, $total, $paid, $failed, $rate, (int) $this->option('stuck-minutes'), $stuck, $noTickets));

            if ($version === 'v3' && $total >= 5 && $rate >= (float) $this->option('max-failure-rate')) {
                $alerts[] = "v3 checkout failure rate {$rate}% ({$failed}/{$total})";
            }
            if ($noTickets > 0) {
                $alerts[] = "{$noTickets} paid {$version} order(s) have no tickets issued";
            }
        }

        $events = WebhookEvent::query()->where('provider', 'fawaterak')->where('received_at', '>=', $since);
        $badSig = (clone $events)->whereIn('signature_status', ['invalid', 'missing'])->count();
        $review = (clone $events)->where('processing_status', 'needs_review')->count();
        $this->line("callbacks: rejected signatures {$badSig} | needing review {$review}");
        if ($badSig >= 10) {
            $alerts[] = "{$badSig} Fawaterk webhooks with an invalid/missing signature";
        }
        if ($review >= 5) {
            $alerts[] = "{$review} Fawaterk webhooks need review (unmatched or inconsistent)";
        }

        foreach ($alerts as $a) {
            $this->error('ALERT: '.$a);
            Log::warning('Fawaterk health alert: '.$a);
        }

        return $alerts === [] ? self::SUCCESS : self::FAILURE;
    }
}
