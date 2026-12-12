<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureAdminPanelAccess;
use App\Models\Event;
use App\Models\ScanLog;
use App\Models\Ticket;
use App\Models\User;
use App\Services\ScannerAttendance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Permission;
use Tests\Support\BuildsOrders;
use Tests\TestCase;

/** Scanner entry history + check-out. The JSON endpoints are the contract the mobile scanner uses; the web scanner renders the same service. */
class ScannerEntryHistoryTest extends TestCase
{
    use BuildsOrders, RefreshDatabase;

    private User $ahmed;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(EnsureAdminPanelAccess::class);
        $this->ahmed = $this->staff('Ahmed');
    }

    private function staff(string $name, array $perms = ['scanner.access']): User
    {
        foreach ($perms as $p) {
            Permission::findOrCreate($p, 'web');
        }

        return tap(User::factory()->create(['name' => $name]))->givePermissionTo($perms);
    }

    private function ticket(string $n = '8880000001', ?Event $event = null, array $o = []): Ticket
    {
        $event ??= $this->makeEvent(['name' => 'Alpha Night']);

        return Ticket::create($o + ['name' => 'Alpha Night - GA', 'price' => 10, 'status' => 'not_checked_in', 'ticket_number' => $n, 'qr_payload' => $n, 'event_id' => $event->id]);
    }

    private function in(Ticket $t, ?User $by = null, array $h = [])
    {
        return $this->actingAs($by ?? $this->ahmed)->post(route('admin.tickets.scanner.status', $t), ['status' => 'checked_in'], $h + ['Accept' => 'application/json']);
    }

    private function out(Ticket $t, ?User $by = null, array $h = [])
    {
        return $this->actingAs($by ?? $this->ahmed)->post(route('admin.tickets.scanner.check-out', $t), [], $h + ['Accept' => 'application/json']);
    }

    private function lookup(Ticket $t, array $h = [], array $d = [])
    {
        return $this->actingAs($this->ahmed)->post(route('admin.tickets.scanner.lookup'), ['code' => $t->ticket_number] + $d, $h + ['Accept' => 'application/json']);
    }

    private function att(Ticket $t): array
    {
        return app(ScannerAttendance::class)->toArray($t->fresh());
    }

    public function test_a_ticket_without_activity_shows_no_history_and_is_not_checked_in(): void
    {
        $t = $this->ticket();
        $r = $this->lookup($t)->assertOk();

        $this->assertSame('not_checked_in', $r->json('attendance.state'));
        $this->assertSame([], $r->json('attendance.history'));
        $this->assertTrue($r->json('attendance.can_check_in'));
        $this->assertFalse($r->json('attendance.can_check_out'));
        $this->assertStringContainsString('No entry history yet', $r->json('html'));
        $this->assertStringNotContainsString('data-check-out', $r->json('html'));
    }

    public function test_first_check_in_is_recorded_once_with_staff_event_and_exact_time(): void
    {
        $t = $this->ticket();
        Carbon::setTestNow('2026-12-31 19:35:00');
        $r = $this->in($t)->assertOk();
        Carbon::setTestNow();

        $a = $r->json('attendance');
        $this->assertSame('inside', $a['state']);
        $this->assertCount(1, $a['history']);
        $this->assertSame(['check_in', 'Ahmed', 'Alpha Night'], [$a['history'][0]['action'], $a['history'][0]['staff'], $a['history'][0]['event']]);
        $this->assertTrue(Carbon::parse($a['history'][0]['at'])->equalTo(Carbon::parse('2026-12-31 19:35:00')));
        $this->assertTrue($a['can_check_out']);
        $this->assertFalse($a['can_check_in']);
        $this->assertStringContainsString('31 Dec 2026, 7:35 PM', $r->json('html'));
        $this->assertStringContainsString('data-check-out', $r->json('html'));
    }

    public function test_check_out_moves_the_ticket_outside_records_history_and_keeps_validity(): void
    {
        $t = $this->ticket();
        $this->in($t);
        $this->travel(3)->hours();
        $r = $this->out($t)->assertOk();

        $a = $r->json('attendance');
        $this->assertSame('checked_out', $a['state']);
        $this->assertSame(['check_out', 'check_in'], array_column($a['history'], 'action'), 'newest first');
        $this->assertSame('Ahmed', $a['history'][0]['staff']);
        $this->assertNotNull($a['last_check_out']);
        $this->assertNotNull($a['last_check_in']);
        $this->assertTrue($a['valid']);
        $this->assertSame('not_checked_in', $t->fresh()->status, 'dashboards count only tickets currently inside');
        $this->assertNotNull($t->fresh()->checked_in_at, 'the original entry time is preserved');
        $this->assertNull($t->fresh()->canceled_at);
        $this->assertSame(1, ScanLog::where('ticket_id', $t->id)->where('action', 'check_out')->count());
    }

    public function test_check_in_after_check_out_creates_a_full_multi_day_history(): void
    {
        $t = $this->ticket();
        $mohamed = $this->staff('Mohamed');
        Carbon::setTestNow('2026-12-31 19:35:00');
        $this->in($t);
        Carbon::setTestNow('2027-01-01 03:10:00');
        $this->out($t);
        Carbon::setTestNow('2027-01-01 20:20:00');
        $r = $this->in($t, $mohamed)->assertOk();
        Carbon::setTestNow();

        $h = $r->json('attendance.history');
        $this->assertSame(['check_in', 'check_out', 'check_in'], array_column($h, 'action'));
        $this->assertSame(['Mohamed', 'Ahmed', 'Ahmed'], array_column($h, 'staff'));
        $this->assertSame('inside', $r->json('attendance.state'));
        $html = $r->json('html');
        $this->assertStringContainsString('1 Jan 2027, 8:20 PM', $html);
        $this->assertStringContainsString('1 Jan 2027, 3:10 AM', $html);
        $this->assertStringContainsString('31 Dec 2026, 7:35 PM', $html);
        $this->assertLessThan(strpos($html, '3:10 AM'), strpos($html, '8:20 PM'), 'newest action is listed first');
    }

    public function test_duplicate_check_in_and_duplicate_check_out_are_refused_without_extra_history(): void
    {
        $t = $this->ticket();
        $this->in($t)->assertOk();
        $this->in($t)->assertStatus(409)->assertJsonPath('ok', false);
        $this->out($t)->assertOk();
        $this->out($t)->assertStatus(409)->assertJsonPath('ok', false);

        $this->assertCount(2, $this->att($t)['history'], 'one check-in + one check-out; rejections are audited separately');
        $this->assertSame(1, ScanLog::where('ticket_id', $t->id)->where('action', 'check_out_rejected_not_inside')->count());
    }

    public function test_check_out_of_a_ticket_that_never_entered_is_refused(): void
    {
        $t = $this->ticket();
        $this->out($t)->assertStatus(409);
        $this->assertSame('not_checked_in', $this->att($t)['state']);
        $this->assertSame([], $this->att($t)['history']);
    }

    public function test_canceled_and_refunded_tickets_cannot_check_in_or_out_and_are_not_altered(): void
    {
        $canceled = $this->ticket('8880000002', null, ['status' => 'canceled', 'canceled_at' => now()]);
        $this->in($canceled)->assertStatus(409);
        $this->out($canceled)->assertStatus(409);
        $this->assertSame('canceled', $canceled->fresh()->status);
        $this->assertSame('canceled', $this->att($canceled)['state']);
        $this->assertFalse($this->att($canceled)['can_check_in']);

        // checked in, then canceled/refunded: check-out must not "revive" it
        $refunded = $this->ticket('8880000003');
        $this->in($refunded);
        $refunded->forceFill(['status' => 'canceled', 'canceled_at' => now(), 'cancellation_source' => Ticket::SOURCE_REFUND])->save();
        $this->out($refunded)->assertStatus(409);
        $this->in($refunded)->assertStatus(409);
        $this->assertSame('canceled', $refunded->fresh()->status);
        $this->assertSame('canceled', $this->att($refunded)['state']);
        $this->assertCount(1, $this->att($refunded)['history'], 'history is kept for a refunded ticket');
    }

    public function test_re_entry_can_be_switched_off_and_never_revalidates_anything(): void
    {
        $t = $this->ticket();
        $this->in($t);
        $this->out($t);

        config(['scanner.allow_reentry' => false]);
        $this->assertFalse($this->att($t)['can_check_in']);
        $this->in($t)->assertStatus(409);
        $this->assertSame('checked_out', $this->att($t)['state']);

        config(['scanner.allow_reentry' => true]);
        $this->in($t)->assertOk();
    }

    public function test_unauthorized_staff_and_other_events_are_refused(): void
    {
        $t = $this->ticket();
        $this->in($t);

        $nobody = $this->staff('Nobody', []);
        $this->out($t, $nobody)->assertForbidden();
        $this->in($this->ticket('8880000004'), $nobody)->assertForbidden();
        $this->assertSame('inside', $this->att($t)['state']);

        // a scanner limited to another event cannot touch this ticket
        $other = $this->makeEvent(['name' => 'Beta Night']);
        $limited = $this->staff('Limited');
        $limited->managedEvents()->attach($other->id);
        $this->out($t, $limited)->assertForbidden();
        $this->lookup($t)->assertOk();
        $this->actingAs($limited)->post(route('admin.tickets.scanner.lookup'), ['code' => $t->ticket_number], ['Accept' => 'application/json'])->assertNotFound();
        $this->assertSame('inside', $this->att($t)['state']);
    }

    public function test_legacy_tickets_show_their_check_in_time_without_inventing_history(): void
    {
        $legacy = $this->ticket('8880000005', null, ['status' => 'checked_in', 'checked_in_at' => Carbon::parse('2026-11-20 21:00:00')]);

        $a = $this->att($legacy);
        $this->assertSame('inside', $a['state']);
        $this->assertSame([], $a['history'], 'no log exists, so none is invented');
        $this->assertTrue(Carbon::parse($a['last_check_in'])->equalTo(Carbon::parse('2026-11-20 21:00:00')));

        // and it can be checked out like any other ticket
        $this->out($legacy)->assertOk();
        $this->assertSame(['check_out'], array_column($this->att($legacy)['history'], 'action'));
        $this->assertSame('checked_out', $this->att($legacy)['state']);
    }

    public function test_historical_logs_are_reused_and_lookups_rejections_and_cancellations_are_not_history(): void
    {
        $t = $this->ticket();
        $base = ['ticket_id' => $t->id, 'event_name' => 'Alpha Night', 'ticket_number' => $t->ticket_number, 'scanner_name' => 'Old Scanner'];
        ScanLog::create($base + ['action' => 'status_update', 'previous_status' => 'not_checked_in', 'new_status' => 'checked_in', 'scanned_at' => '2026-10-01 20:00:00']);
        ScanLog::create($base + ['action' => 'lookup_success', 'previous_status' => 'checked_in', 'new_status' => 'checked_in', 'scanned_at' => '2026-10-01 20:05:00']);
        ScanLog::create($base + ['action' => 'status_update_rejected_duplicate', 'previous_status' => 'checked_in', 'new_status' => 'checked_in', 'scanned_at' => '2026-10-01 20:06:00']);
        ScanLog::create($base + ['action' => 'status_update', 'previous_status' => 'checked_in', 'new_status' => 'not_checked_in', 'scanned_at' => '2026-10-01 23:00:00']); // legacy undo = leaving

        $h = $this->att($t)['history'];
        $this->assertSame(['check_out', 'check_in'], array_column($h, 'action'));
        $this->assertSame('Old Scanner', $h[1]['staff']);
        $this->assertSame(4, ScanLog::count(), 'reading history writes nothing');
    }

    public function test_concurrent_or_stale_actions_record_exactly_one_transition(): void
    {
        $t = $this->ticket();
        $this->in($t);

        // two scanners tap Check-out on the same stale screen: the row is locked and re-read, so only the first one wins
        $first = $this->out($t);
        $second = $this->out($t);
        $this->assertSame([200, 409], [$first->status(), $second->status()]);
        $this->assertSame(1, ScanLog::where('action', 'check_out')->count());

        // and two scanners tapping Check-in
        $a = $this->in($t);
        $b = $this->in($t);
        $this->assertSame([200, 409], [$a->status(), $b->status()]);
        $this->assertSame(2, ScanLog::where('action', 'status_update')->where('new_status', 'checked_in')->count());
    }

    public function test_web_forms_and_the_mobile_json_contract_agree(): void
    {
        $t = $this->ticket();
        $this->actingAs($this->ahmed)->post(route('admin.tickets.scanner.status', $t), ['status' => 'checked_in'])->assertRedirect()->assertSessionHas('success');
        $page = $this->actingAs($this->ahmed)->get(route('admin.tickets.scanner', ['code' => $t->ticket_number]))->assertOk();
        $page->assertSee('Currently Inside')->assertSee('Check Out')->assertSee('Entry History');

        $json = $this->lookup($t)->json();
        $this->assertSame('inside', $json['attendance']['state']);
        $this->assertStringContainsString('Currently Inside', $json['html']);

        $this->actingAs($this->ahmed)->post(route('admin.tickets.scanner.check-out', $t))->assertRedirect()->assertSessionHas('success');
        $json = $this->lookup($t)->json();
        $this->assertSame('checked_out', $json['attendance']['state']);
        $this->assertStringContainsString('Checked Out', $json['html']);
        $this->assertSame($this->att($t)['history'], $json['attendance']['history']);
    }

    public function test_the_scanner_speaks_english_and_arabic_per_request(): void
    {
        $t = $this->ticket();
        $this->in($t);

        $en = $this->lookup($t, [], ['lang' => 'en'])->json();
        $this->assertStringContainsString('Entry History', $en['html']);
        $this->assertStringContainsString('Currently Inside', $en['html']);

        $ar = $this->lookup($t, ['Accept-Language' => 'ar'])->json();
        $this->assertStringContainsString('سجل الدخول', $ar['html']);
        $this->assertStringContainsString('بالداخل حالياً', $ar['html']);
        $this->assertStringContainsString('تسجيل خروج', $ar['html']);

        $r = $this->out($t, null, ['Accept-Language' => 'ar'])->assertOk();
        $this->assertSame('تم تسجيل خروج التذكرة.', $r->json('message'));
        $this->assertStringContainsString('تم تسجيل الخروج', $r->json('html'));
        $this->out($t, null, ['Accept-Language' => 'ar'])->assertStatus(409)->assertJsonPath('message', 'لم يسجَّل دخول — لا يوجد ما يُسجَّل خروجه.');
    }
}
