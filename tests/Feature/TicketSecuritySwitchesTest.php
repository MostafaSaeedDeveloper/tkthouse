<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureAdminPanelAccess;
use App\Models\IssuedTicket;
use App\Models\Ticket;
use App\Models\User;
use App\Support\TicketLinks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Permission;
use Tests\Support\BuildsOrders;
use Tests\TestCase;

/**
 * S1 switches (config/tickets.php). The first test proves the DEFAULTS change nothing for existing tickets or the
 * scanner; the rest prove each switch does what it says once turned on.
 */
class TicketSecuritySwitchesTest extends TestCase
{
    use BuildsOrders, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::preventStrayRequests();
    }

    private function scanner(): User
    {
        $this->withoutMiddleware(EnsureAdminPanelAccess::class);
        Permission::findOrCreate('scanner.access', 'web');

        return tap(User::factory()->create())->givePermissionTo('scanner.access');
    }

    private function customer(): User
    {
        return User::factory()->create(['email_verified_at' => now()]);
    }

    private function issue(): IssuedTicket
    {
        $user = $this->customer();
        $order = $this->makePendingOrder($user, null, 1);
        $order->forceFill(['status' => 'paid', 'paid_at' => now(), 'owner_unverified' => false])->save(); // real TicketIssuanceService

        return $order->fresh()->issuedTickets()->firstOrFail();
    }

    /* ------------------------------------------------------------ S1 defaults = today's behaviour */

    public function test_defaults_keep_the_qr_payload_and_scanner_unchanged(): void
    {
        $issued = $this->issue();
        $number = $issued->ticket_number;

        $this->assertMatchesRegularExpression('/^\d{11}$/', $number, 'ticket number format unchanged');
        $this->assertSame($number, Ticket::query()->where('ticket_number', $number)->value('qr_payload'), 'QR payload = ticket number, as before');
        $this->assertSame($number, $issued->qrPayload());
        $this->actingAs($this->scanner())->postJson(route('admin.tickets.scanner.lookup'), ['code' => $number])->assertOk()->assertJson(['ok' => true]);
    }

    // S2 (download grants) and S3 (local QR rendering) are no longer switches: see TicketAccessSecurityTest.

    /* ------------------------------------------------------------ S1 */

    public function test_secure_payloads_for_new_tickets_and_strict_scanner(): void
    {
        $old = $this->issue(); // issued before the switch
        config(['tickets.secure_qr_payload' => true]);
        $new = $this->issue();

        $newPayload = Ticket::query()->where('ticket_number', $new->ticket_number)->value('qr_payload');
        $this->assertTrue(TicketLinks::isSecurePayload($newPayload));
        $this->assertDoesNotMatchRegularExpression('/\d{8,}/', $newPayload, 'never misread as a ticket number by the scanner');
        $this->assertSame($newPayload, $new->qrPayload());
        $this->assertSame($old->ticket_number, $old->fresh()->qrPayload(), 'old tickets keep their QR');

        $scanner = $this->scanner();
        $lookup = fn ($code) => $this->actingAs($scanner)->postJson(route('admin.tickets.scanner.lookup'), ['code' => $code]);

        // Not strict yet: everything scans as before, the new QR too.
        $lookup($newPayload)->assertOk();
        $lookup($new->ticket_number)->assertOk();
        $lookup($old->ticket_number)->assertOk();

        config(['tickets.scanner_require_secure_payload' => true]);
        $lookup($newPayload)->assertOk();
        $lookup($new->ticket_number)->assertNotFound(); // a QR made from a guessed number is refused
        $lookup($old->ticket_number)->assertOk(); // pre-switch tickets are unaffected

    }
}
