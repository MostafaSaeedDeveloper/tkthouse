<?php

namespace App\Console\Commands;

use App\Models\Ticket;
use App\Models\TicketDownloadGrant;
use App\Services\Tickets\TicketAccess;
use Illuminate\Console\Command;

/** S2 support tool: revoke every open download link of one ticket (lost phone, forwarded link, dispute). */
class RevokeTicketLinks extends Command
{
    protected $signature = 'tickets:revoke-links {ticket_number : The ticket number} {--prune : Also delete grants that expired more than 30 days ago}';

    protected $description = 'Revoke all unauthenticated download links of a ticket';

    public function handle(TicketAccess $access): int
    {
        $ticket = Ticket::withTrashed()->where('ticket_number', (string) $this->argument('ticket_number'))->first();
        if (! $ticket) {
            $this->error('No ticket with that number.');

            return self::FAILURE;
        }

        $this->info('Revoked '.$access->revokeAll($ticket).' link(s) for ticket '.$ticket->ticket_number.'.');

        if ($this->option('prune')) {
            $this->info('Pruned '.TicketDownloadGrant::query()->where('expires_at', '<', now()->subDays(30))->delete().' expired grant(s).');
        }

        return self::SUCCESS;
    }
}
