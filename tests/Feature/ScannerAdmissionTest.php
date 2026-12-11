<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureAdminPanelAccess;
use App\Models\Event;
use App\Models\ScanLog;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Tickets\TicketCheckIn;
use App\Support\TicketLinks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Permission;
use Tests\Support\BuildsOrders;
use Tests\TestCase;

/**
 * Website scanner admission rules (docs/security-hotfix/SECURITY_FINDINGS.md, S6 and scanner sections), exercised through
 * the real scanner routes. Synthetic tickets only. True multi-process races are in Mysql\ScannerConcurrencyMysqlTest.
 */
class ScannerAdmissionTest extends TestCase
{
    use BuildsOrders, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::preventStrayRequests(); // nothing on the scanner path may call out
        $this->withoutMiddleware(EnsureAdminPanelAccess::class);
        Permission::findOrCreate('scanner.access', 'web');
    }

    private function scanner(array $events = []): User
    {
        $user = tap(User::factory()->create())->givePermissionTo('scanner.access');
        if ($events) {
            $user->managedEvents()->sync(collect($events)->pluck('id')->all());
        }

        return $user->fresh();
    }

    /** A ticket issued by the real TicketIssuanceService for a paid order. */
    private function issued(?Event $event = null): Ticket
    {
        $owner = User::factory()->create(['email_verified_at' => now()]);
        $order = $this->makePendingOrder($owner, $event, 1);
        $order->forceFill(['status' => 'paid', 'paid_at' => now(), 'owner_unverified' => false])->save();

        return Ticket::query()->where('ticket_number', $order->fresh()->issuedTickets()->value('ticket_number'))->firstOrFail();
    }

    private function lookup(User $staff, string $code)
    {
        return $this->actingAs($staff)->postJson(route('admin.tickets.scanner.lookup'), ['code' => $code]);
    }

    private function checkIn(User $staff, Ticket $ticket, string $status = 'checked_in')
    {
        return $this->actingAs($staff)->post(route('admin.tickets.scanner.status', $ticket), ['status' => $status]);
    }

    public function test_valid_ticket_is_admitted_once_and_logged(): void
    {
        $ticket = $this->issued();
        $staff = $this->scanner();

        $this->lookup($staff, $ticket->ticket_number)->assertOk()->assertJson(['ok' => true]);
        $this->checkIn($staff, $ticket)->assertSessionHas('success');
        $this->assertSame('checked_in', $ticket->fresh()->status);
        $this->assertNotNull($ticket->fresh()->checked_in_at);
        $this->assertSame(1, ScanLog::where('ticket_id', $ticket->id)->where('action', 'status_update')->where('new_status', 'checked_in')->count());

        // Second scan of the same ticket: refused, logged, still one admission.
        $this->checkIn($staff, $ticket)->assertSessionHas('error', fn ($m) => str_contains($m, 'ALREADY CHECKED IN'));
        $this->assertSame(1, ScanLog::where('ticket_id', $ticket->id)->where('action', 'status_update')->count());
        $this->assertSame(1, ScanLog::where('ticket_id', $ticket->id)->where('action', 'status_update_rejected_duplicate')->count());
    }

    public function test_staff_canceled_ticket_is_refused_and_cannot_be_reactivated_from_the_scanner(): void
    {
        $ticket = $this->issued();
        $ticket->update(['status' => 'canceled', 'canceled_at' => now()]); // canceled by staff in the dashboard, not by a refund
        $this->assertFalse($ticket->fresh()->isRefundCanceled());
        $staff = $this->scanner();

        // Lookup says "entry denied" and offers no Check In button.
        $response = $this->lookup($staff, $ticket->ticket_number)->assertStatus(409)->assertJson(['ok' => false, 'admit' => false, 'code' => 'canceled']);
        $this->assertStringContainsString('Entry Denied', $response->json('html'));
        $this->assertStringNotContainsString('value="checked_in"', $response->json('html'));

        // A crafted POST is refused on the server too, and the ticket stays canceled.
        $this->checkIn($staff, $ticket)->assertSessionHas('error', fn ($m) => str_contains($m, 'CANCELED'));
        $this->assertSame('canceled', $ticket->fresh()->status);
        $this->assertNull($ticket->fresh()->checked_in_at);

        // Reactivate-then-admit through the scanner is not possible either.
        $this->checkIn($staff, $ticket, 'not_checked_in')->assertSessionHas('error');
        $this->assertSame('canceled', $ticket->fresh()->status);

        $this->assertSame(2, ScanLog::where('ticket_id', $ticket->id)->where('action', 'status_update_rejected_canceled')->count());
        $this->assertSame(1, ScanLog::where('ticket_id', $ticket->id)->where('action', 'lookup_rejected_canceled')->count());
        $this->assertSame(0, ScanLog::where('ticket_id', $ticket->id)->where('action', 'status_update')->count());
    }

    public function test_an_administrator_can_still_reactivate_a_canceled_ticket_in_the_dashboard(): void
    {
        $ticket = $this->issued();
        $ticket->update(['status' => 'canceled', 'canceled_at' => now()]);

        // The reactivation path is the admin edit (tickets.update), unchanged by this fix; after it the scanner admits.
        $ticket->update(['status' => 'not_checked_in', 'canceled_at' => null]);
        $this->checkIn($this->scanner(), $ticket)->assertSessionHas('success');
        $this->assertSame('checked_in', $ticket->fresh()->status);
    }

    public function test_refunded_ticket_is_refused(): void
    {
        $ticket = $this->issued();
        $ticket->update(['status' => 'canceled', 'cancellation_source' => Ticket::SOURCE_REFUND, 'cancellation_reason' => 'Refund confirmed', 'canceled_at' => now()]);
        $staff = $this->scanner();

        $this->lookup($staff, $ticket->ticket_number)->assertStatus(409)->assertJson(['code' => 'refunded']);
        $this->checkIn($staff, $ticket)->assertSessionHas('error', fn ($m) => str_contains($m, 'REFUNDED'));
        $this->assertSame('canceled', $ticket->fresh()->status);
    }

    public function test_ticket_canceled_between_lookup_and_check_in_is_refused(): void
    {
        $ticket = $this->issued();
        $staff = $this->scanner();
        $this->lookup($staff, $ticket->ticket_number)->assertOk();

        Ticket::whereKey($ticket->id)->update(['status' => 'canceled']); // canceled at the desk while the scanner shows "found"

        $this->checkIn($staff, $ticket)->assertSessionHas('error');
        $this->assertSame('canceled', $ticket->fresh()->status);
    }

    public function test_stale_second_device_cannot_admit_again(): void
    {
        $ticket = $this->issued();
        $staffA = $this->scanner();
        $staffB = $this->scanner();
        $deviceA = Ticket::find($ticket->id);
        $deviceB = Ticket::find($ticket->id); // both loaded the ticket as "not checked in"

        $svc = app(TicketCheckIn::class);
        $this->assertSame(TicketCheckIn::ADMITTED, $svc->admit($deviceA, $staffA)['result']);
        $this->assertSame(TicketCheckIn::ALREADY_CHECKED_IN, $svc->admit($deviceB, $staffB)['result']);
        $this->assertSame(1, ScanLog::where('ticket_id', $ticket->id)->where('action', 'status_update')->count());
    }

    public function test_wrong_event_unknown_and_malformed_codes_are_refused(): void
    {
        $here = $this->makeEvent(['name' => 'Here Night']);
        $there = $this->makeEvent(['name' => 'There Night']);
        $ticketThere = $this->issued($there);
        $staffHere = $this->scanner([$here]);

        $this->lookup($staffHere, $ticketThere->ticket_number)->assertNotFound();   // another event: not found for this scanner
        $this->checkIn($staffHere, $ticketThere)->assertForbidden();               // and cannot be admitted by id
        $this->assertSame('not_checked_in', $ticketThere->fresh()->status);

        // The shared engine refuses a ticket of another event when an event is given (the mobile scanner passes one).
        $result = app(TicketCheckIn::class)->admit($ticketThere, $staffHere, ['event' => $here]);
        $this->assertSame(TicketCheckIn::WRONG_EVENT, $result['result']);
        $this->assertSame('not_checked_in', $ticketThere->fresh()->status);

        $staff = $this->scanner();
        $this->lookup($staff, '99999999999')->assertNotFound();
        $this->lookup($staff, 'TKH-'.str_repeat('Z', 26))->assertNotFound();
        $this->lookup($staff, '')->assertStatus(422);
        $this->lookup($staff, str_repeat('x', 1001))->assertStatus(422);
        $this->lookup($staff, "<script>alert(1)</script>")->assertNotFound();
    }

    public function test_legacy_and_secure_tickets_both_scan(): void
    {
        $legacy = $this->issued(); // qr_payload = ticket number (today's format)
        $this->assertSame($legacy->ticket_number, $legacy->qr_payload);
        $older = Ticket::create(['ticket_number' => '12345678901', 'name' => 'Old Night - GA', 'status' => 'not_checked_in', 'qr_payload' => null]); // no payload at all

        config(['tickets.secure_qr_payload' => true]);
        $secure = $this->issued();
        $this->assertTrue(TicketLinks::isSecurePayload($secure->qr_payload));

        $staff = $this->scanner();
        $this->lookup($staff, $legacy->ticket_number)->assertOk();
        $this->lookup($staff, 'https://tkthouse.com/t/'.$legacy->ticket_number)->assertOk(); // number inside a URL, as before
        $this->lookup($staff, $older->ticket_number)->assertOk();
        $this->lookup($staff, $secure->qr_payload)->assertOk();
        $this->lookup($staff, $secure->ticket_number)->assertOk(); // strict mode off: the number still works

        foreach ([$legacy, $older, $secure] as $t) {
            $this->checkIn($staff, $t)->assertSessionHas('success');
            $this->assertSame('checked_in', $t->fresh()->status);
        }

        config(['tickets.scanner_require_secure_payload' => true]);
        $this->lookup($staff, $secure->ticket_number)->assertNotFound(); // a code made from the guessable number is refused
        $this->lookup($staff, $secure->qr_payload)->assertOk();
        $this->lookup($staff, $legacy->ticket_number)->assertOk();       // pre-switch tickets unaffected
    }

    public function test_only_scanner_staff_reach_the_scanner(): void
    {
        $ticket = $this->issued();
        $customer = User::factory()->create(['email_verified_at' => now()]);

        $this->actingAs($customer)->postJson(route('admin.tickets.scanner.lookup'), ['code' => $ticket->ticket_number])->assertForbidden();
        $this->actingAs($customer)->post(route('admin.tickets.scanner.status', $ticket), ['status' => 'checked_in'])->assertForbidden();
        $this->assertSame('not_checked_in', $ticket->fresh()->status);

        auth()->logout();
        $this->postJson(route('admin.tickets.scanner.lookup'), ['code' => $ticket->ticket_number])->assertUnauthorized();
    }

    public function test_scanner_page_loads_the_pinned_local_library_only(): void
    {
        $html = $this->actingAs($this->scanner())->get(route('admin.tickets.scanner'))->assertOk()->getContent();

        $this->assertStringNotContainsString('unpkg.com', $html);
        $this->assertMatchesRegularExpression('#<script src="[^"]*/vendor/html5-qrcode/html5-qrcode-2\.3\.9\.min\.js" integrity="(sha384-[A-Za-z0-9+/=]+)"#', $html);
        preg_match('#integrity="(sha384-[A-Za-z0-9+/=]+)"#', $html, $m);

        $file = public_path('vendor/html5-qrcode/html5-qrcode-2.3.9.min.js');
        $this->assertFileExists($file);
        $this->assertSame($m[1], 'sha384-'.base64_encode(hash_file('sha384', $file, true)), 'the integrity attribute matches the served file');
        $this->assertStringContainsString('Html5Qrcode', (string) file_get_contents($file));
    }
}
