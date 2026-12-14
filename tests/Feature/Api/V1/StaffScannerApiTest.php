<?php

namespace Tests\Feature\Api\V1;

use App\Models\Event;
use App\Models\ScanLog;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Mobile\StaffScannerAccess;
use App\Support\TicketLinks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\BuildsMobileApiFixtures;
use Tests\TestCase;

/**
 * Staff scanner API (/api/v1/staff). Synthetic tickets only. Admission itself is TicketCheckIn's job and is covered in
 * depth by ScannerAdmissionTest; here we prove the API uses it, enforces staff permissions on every request, and
 * returns only what the door needs.
 */
class StaffScannerApiTest extends TestCase
{
    use BuildsMobileApiFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::preventStrayRequests();
        config(['mobile.staff_scanner.enabled' => true]);
        Permission::findOrCreate('scanner.access', 'web');
        RateLimiter::clear('staff-manual:1');
    }

    private function staff(array $events = [], array $attrs = []): User
    {
        $user = User::factory()->create(array_merge(['username' => 'door'.random_int(1000, 999999), 'password' => bcrypt('Door-Pass-1'), 'is_active' => true], $attrs));
        Role::findOrCreate('scanner', 'web')->givePermissionTo('scanner.access');
        $user->assignRole('scanner');
        if ($events) {
            $user->managedEvents()->sync(collect($events)->pluck('id')->all());
        }

        return $user->fresh();
    }

    private function staffToken(User $user): string
    {
        return $this->postJson('/api/v1/staff/auth/login', ['login' => $user->username, 'password' => 'Door-Pass-1', 'device_name' => 'Door phone'])
            ->assertOk()->json('data.token');
    }

    /** A paid order's ticket, issued by the real TicketIssuanceService. */
    private function ticketFor(Event $event): Ticket
    {
        $order = $this->makePendingOrder($this->customer(), $event, 1);
        $order->forceFill(['status' => 'paid', 'paid_at' => now(), 'owner_unverified' => false])->save();

        return Ticket::query()->where('ticket_number', $order->fresh()->issuedTickets()->value('ticket_number'))->firstOrFail();
    }

    private function lookup(string $token, Event $event, string $code, string $source = 'camera')
    {
        return $this->bearer($token)->postJson("/api/v1/staff/events/{$event->id}/lookup", ['code' => $code, 'source' => $source]);
    }

    private function checkIn(string $token, Event $event, string $code, string $source = 'camera')
    {
        return $this->bearer($token)->postJson("/api/v1/staff/events/{$event->id}/check-in", ['code' => $code, 'source' => $source]);
    }

    public function test_the_scanner_api_is_off_unless_enabled(): void
    {
        config(['mobile.staff_scanner.enabled' => false]);
        $staff = $this->staff();

        $this->postJson('/api/v1/staff/auth/login', ['login' => $staff->username, 'password' => 'Door-Pass-1'])
            ->assertStatus(503)->assertJson(['code' => 'staff_scanner_disabled']);
    }

    public function test_only_scanner_staff_get_a_staff_token_and_tokens_do_not_cross(): void
    {
        // A customer with correct credentials gets no staff token.
        $customer = $this->customer(['username' => 'buyer1', 'password' => bcrypt('Buyer-Pass-1')]);
        $this->postJson('/api/v1/staff/auth/login', ['login' => 'buyer1', 'password' => 'Buyer-Pass-1'])->assertForbidden()->assertJson(['code' => 'scanner_not_permitted']);
        $this->postJson('/api/v1/staff/auth/login', ['login' => 'buyer1', 'password' => 'wrong'])->assertStatus(422);

        // A customer token cannot call staff endpoints.
        [, $customerToken] = $this->customerWithToken();
        $this->bearer($customerToken)->getJson('/api/v1/staff/me')->assertUnauthorized();

        // A staff token carries only the staff ability and cannot call customer endpoints.
        $staff = $this->staff();
        $token = $this->staffToken($staff);
        $this->assertSame([StaffScannerAccess::ABILITY], $staff->tokens()->first()->abilities);
        $this->bearer($token)->getJson('/api/v1/me')->assertUnauthorized();
        $this->bearer($token)->getJson('/api/v1/staff/me')->assertOk()->assertJsonPath('data.name', $staff->name);

        // Staff still cannot sign in to the customer app (unchanged rule).
        $this->postJson('/api/v1/auth/login', ['login' => $staff->username, 'password' => 'Door-Pass-1'])->assertForbidden();

        // No session: an anonymous request is refused.
        $this->app['auth']->forgetGuards();
        $this->flushHeaders()->getJson('/api/v1/staff/me')->assertUnauthorized();
    }

    public function test_access_ends_when_the_permission_is_removed_the_account_is_disabled_or_the_token_expires(): void
    {
        $event = $this->makeEvent();
        $staff = $this->staff();
        $token = $this->staffToken($staff);
        $this->bearer($token)->getJson('/api/v1/staff/me')->assertOk();

        $staff->removeRole('scanner');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->bearer($token)->postJson("/api/v1/staff/events/{$event->id}/lookup", ['code' => '123'])->assertForbidden()->assertJson(['code' => 'scanner_not_permitted']);
        $this->assertSame(0, $staff->tokens()->count(), 'the token is deleted');

        $other = $this->staff();
        $token2 = $this->staffToken($other);
        $other->forceFill(['is_active' => false])->save();
        $this->bearer($token2)->getJson('/api/v1/staff/me')->assertForbidden();

        $third = $this->staff();
        $token3 = $this->staffToken($third);
        $this->travel(13)->hours(); // shift-length token (12 h)
        $this->bearer($token3)->getJson('/api/v1/staff/me')->assertUnauthorized();
    }

    public function test_event_selector_lists_only_permitted_events_and_other_events_are_refused(): void
    {
        $mine = $this->makeEvent(['name' => 'Mine Night']);
        $other = $this->makeEvent(['name' => 'Other Night']);
        $past = $this->makeEvent(['name' => 'Old Night', 'event_date' => now()->subDays(10)->toDateString()]);

        $assigned = $this->staff([$mine]);
        $token = $this->staffToken($assigned);
        $this->assertSame([$mine->id], collect($this->bearer($token)->getJson('/api/v1/staff/me')->json('data.events'))->pluck('id')->all());
        $this->bearer($token)->getJson("/api/v1/staff/events/{$other->id}/summary")->assertForbidden()->assertJson(['code' => 'event_not_permitted']);
        $this->lookup($token, $other, '123456789012')->assertForbidden();
        $this->checkIn($token, $other, '123456789012')->assertForbidden();

        // Staff with no assigned events see current and upcoming events (as on the website: no assignment = no limit).
        $free = $this->staffToken($this->staff());
        $ids = collect($this->bearer($free)->getJson('/api/v1/staff/me')->json('data.events'))->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$mine->id, $other->id], $ids);
        $this->assertNotContains($past->id, $ids);
    }

    public function test_lookup_changes_nothing_and_check_in_is_a_separate_staff_action(): void
    {
        $event = $this->makeEvent(['name' => 'Door Night']);
        $token = $this->staffToken($this->staff());
        $valid = $this->ticketFor($event);

        // Step 1: reading the QR only looks the ticket up (as on the website scanner).
        $response = $this->lookup($token, $event, $valid->qr_payload)->assertOk()
            ->assertJsonPath('data.result', 'ready')->assertJsonPath('data.admitted', false)->assertJsonPath('data.can_check_in', true)
            ->assertJsonPath('data.ticket.ticket_number', $valid->ticket_number)
            ->assertJsonPath('data.ticket.holder_name', $valid->holder_name)
            ->assertJsonPath('data.ticket.status', 'not_checked_in');
        $this->assertArrayNotHasKey('holder_email', $response->json('data.ticket'));
        $this->assertArrayNotHasKey('holder_phone', $response->json('data.ticket'));
        $this->assertStringNotContainsString((string) $valid->holder_email, $response->getContent());
        $this->assertSame('no-store', explode(',', (string) $response->headers->get('Cache-Control'))[0]);
        $this->assertSame('not_checked_in', $valid->fresh()->status);
        $this->assertNull($valid->fresh()->checked_in_at);
        $this->lookup($token, $event, $valid->qr_payload)->assertJsonPath('data.result', 'ready');
        $this->assertSame('not_checked_in', $valid->fresh()->status, 'looking up twice still changes nothing');
        $this->assertSame(2, ScanLog::where('ticket_id', $valid->id)->where('action', 'lookup_success')->count());
        $this->assertSame(0, ScanLog::where('ticket_id', $valid->id)->where('action', 'status_update')->count());

        // Step 2: the staff member presses "Check in".
        $this->checkIn($token, $event, $valid->qr_payload)->assertOk()
            ->assertJsonPath('data.result', 'admitted')->assertJsonPath('data.admitted', true)->assertJsonPath('data.can_check_in', false)
            ->assertJsonPath('data.ticket.status', 'checked_in');
        $this->assertSame('checked_in', $valid->fresh()->status);
        $this->assertNotNull($valid->fresh()->checked_in_at);

        // Afterwards: lookup says already checked in (no button); a repeated check-in is refused and changes nothing.
        $this->lookup($token, $event, $valid->ticket_number)->assertJsonPath('data.result', 'already_checked_in')->assertJsonPath('data.can_check_in', false);
        $at = $valid->fresh()->checked_in_at;
        $this->checkIn($token, $event, $valid->ticket_number)->assertJsonPath('data.result', 'already_checked_in')->assertJsonPath('data.admitted', false);
        $this->assertEquals($at, $valid->fresh()->checked_in_at);
        $this->assertSame(1, ScanLog::where('ticket_id', $valid->id)->where('action', 'status_update')->count());
    }

    public function test_refused_tickets_are_refused_at_lookup_and_at_check_in_without_changes(): void
    {
        $event = $this->makeEvent(['name' => 'Door Night']);
        $elsewhere = $this->makeEvent(['name' => 'Elsewhere Night']);
        $token = $this->staffToken($this->staff());

        $canceled = $this->ticketFor($event);
        $canceled->update(['status' => 'canceled', 'canceled_at' => now()]);
        $this->lookup($token, $event, $canceled->ticket_number)->assertJsonPath('data.result', 'canceled')->assertJsonPath('data.can_check_in', false);
        $this->checkIn($token, $event, $canceled->ticket_number)->assertJsonPath('data.result', 'canceled')->assertJsonPath('data.admitted', false);
        $this->assertSame('canceled', $canceled->fresh()->status);

        $refunded = $this->ticketFor($event);
        $refunded->update(['status' => 'canceled', 'cancellation_source' => Ticket::SOURCE_REFUND, 'canceled_at' => now()]);
        $this->lookup($token, $event, $refunded->ticket_number)->assertJsonPath('data.result', 'refunded')->assertJsonPath('data.ticket.status', 'refunded');
        $this->checkIn($token, $event, $refunded->ticket_number)->assertJsonPath('data.result', 'refunded');
        $this->assertSame('canceled', $refunded->fresh()->status);

        $foreign = $this->ticketFor($elsewhere);
        $wrong = $this->lookup($token, $event, $foreign->ticket_number)->assertJsonPath('data.result', 'wrong_event')
            ->assertJsonPath('data.can_check_in', false)->assertJsonPath('data.ticket.event_name', 'Elsewhere Night');
        $this->assertArrayNotHasKey('holder_name', $wrong->json('data.ticket'));
        $this->checkIn($token, $event, $foreign->ticket_number)->assertJsonPath('data.result', 'wrong_event');
        $this->assertSame('not_checked_in', $foreign->fresh()->status);
        $this->assertTrue(ScanLog::where('ticket_id', $foreign->id)->where('action', 'lookup_rejected_wrong_event')->exists());

        // A ticket canceled between lookup and "Check in" is refused at check-in.
        $late = $this->ticketFor($event);
        $this->lookup($token, $event, $late->ticket_number)->assertJsonPath('data.result', 'ready');
        $late->update(['status' => 'canceled', 'canceled_at' => now()]);
        $this->checkIn($token, $event, $late->ticket_number)->assertJsonPath('data.result', 'canceled')->assertJsonPath('data.admitted', false);

        foreach (['lookup', 'checkIn'] as $step) {
            $this->{$step}($token, $event, '99999999999')->assertJsonPath('data.result', 'not_found');
            $this->{$step}($token, $event, 'TKH-'.str_repeat('Q', 26))->assertJsonPath('data.result', 'not_found');
            $this->{$step}($token, $event, '')->assertStatus(422);
            $this->{$step}($token, $event, str_repeat('x', 1001))->assertStatus(422);
        }

        // The secret part of a scanned code is never stored for unknown codes.
        $this->assertFalse(ScanLog::query()->where('payload', 'like', 'TKH-%')->exists());
    }

    public function test_legacy_and_secure_qr_codes_both_work(): void
    {
        $event = $this->makeEvent();
        $token = $this->staffToken($this->staff());
        $legacy = $this->ticketFor($event);
        config(['tickets.secure_qr_payload' => true]);
        $secure = $this->ticketFor($event);
        $this->assertTrue(TicketLinks::isSecurePayload($secure->qr_payload));

        foreach ([$legacy->ticket_number, $secure->qr_payload] as $code) {
            $this->lookup($token, $event, $code)->assertJsonPath('data.result', 'ready');
            $this->checkIn($token, $event, $code)->assertJsonPath('data.result', 'admitted');
        }
        $this->assertFalse(ScanLog::query()->where('payload', $secure->qr_payload)->exists(), 'the scan log keeps the ticket number, not the secure payload');
    }

    public function test_two_devices_checking_in_the_same_ticket_admit_it_once(): void
    {
        $event = $this->makeEvent();
        $ticket = $this->ticketFor($event);
        $a = $this->staffToken($this->staff());
        $b = $this->staffToken($this->staff());

        // Both doors see "ready" before either presses the button.
        $this->lookup($a, $event, $ticket->ticket_number)->assertJsonPath('data.result', 'ready');
        $this->lookup($b, $event, $ticket->ticket_number)->assertJsonPath('data.result', 'ready');

        $results = [
            $this->checkIn($a, $event, $ticket->ticket_number)->json('data.result'),
            $this->checkIn($b, $event, $ticket->ticket_number)->json('data.result'),
        ];
        sort($results);
        $this->assertSame(['admitted', 'already_checked_in'], $results);
        $this->assertSame(1, ScanLog::where('ticket_id', $ticket->id)->where('action', 'status_update')->count());
    }

    public function test_manual_lookups_are_rate_limited(): void
    {
        $event = $this->makeEvent();
        $staff = $this->staff();
        $token = $this->staffToken($staff);
        RateLimiter::clear('staff-manual:'.$staff->id);

        for ($i = 0; $i < 30; $i++) {
            $this->lookup($token, $event, (string) (10000000000 + $i), 'manual')->assertOk();
        }
        $this->lookup($token, $event, '10000000099', 'manual')->assertStatus(429)->assertJson(['code' => 'too_many_attempts']);
        $this->lookup($token, $event, '10000000099', 'camera')->assertOk(); // camera scans are not slowed by typed ones
    }

    public function test_summary_counts_come_from_the_server(): void
    {
        $event = $this->makeEvent();
        $staff = $this->staff();
        $token = $this->staffToken($staff);
        $in = $this->ticketFor($event);
        $this->ticketFor($event);
        $canceled = $this->ticketFor($event);
        $canceled->update(['status' => 'canceled']);

        $this->lookup($token, $event, $in->ticket_number);         // ready: not a scan result in the list
        $this->checkIn($token, $event, $in->ticket_number);        // admitted
        $this->lookup($token, $event, $in->ticket_number);         // already checked in → refused entry
        $this->lookup($token, $event, $canceled->ticket_number);   // canceled → refused entry

        $data = $this->bearer($token)->getJson("/api/v1/staff/events/{$event->id}/summary")->assertOk()->json('data');
        $this->assertSame(['checked_in' => 1, 'remaining' => 1, 'canceled' => 1, 'refunded' => 0, 'rejected_scans' => 2], $data['counts']);
        $this->assertSame(['canceled', 'already_checked_in', 'admitted'], collect($data['recent'])->pluck('result')->all());
        $this->assertTrue($data['recent'][0]['by_me']);
        $this->assertSame(3, $data['recent_meta']['total']);
        $this->assertArrayNotHasKey('holder_name', $data['recent'][0]);

        $this->bearer($token)->postJson('/api/v1/staff/auth/logout')->assertOk();
        $this->assertSame(0, $staff->tokens()->count());
    }

    public function test_there_is_no_check_out_or_reset_endpoint(): void
    {
        $event = $this->makeEvent();
        $token = $this->staffToken($this->staff());
        $ticket = $this->ticketFor($event);
        $this->checkIn($token, $event, $ticket->ticket_number)->assertJsonPath('data.result', 'admitted');

        foreach (['scan', 'check-out', 'checkout', 'reset'] as $path) {
            $this->bearer($token)->postJson("/api/v1/staff/events/{$event->id}/{$path}", ['code' => $ticket->ticket_number])->assertNotFound();
        }
        $this->assertSame('checked_in', $ticket->fresh()->status);
    }
}
