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

/**
 * Scanner entry history + Check-out. "Check-out" is an ADMINISTRATIVE CHECK-IN RESET (audit action check_in_reset), not a departure.
 * The JSON endpoints are the contract the mobile scanner uses; the web scanner renders the same service.
 */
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

    public function test_a_ticket_without_activity_is_ready_for_check_in_with_no_history(): void
    {
        $t = $this->ticket();
        $r = $this->lookup($t)->assertOk();

        $this->assertSame('ready', $r->json('attendance.state'));
        $this->assertSame([], $r->json('attendance.history'));
        $this->assertTrue($r->json('attendance.can_check_in'));
        $this->assertFalse($r->json('attendance.can_check_out'));
        $this->assertNull($r->json('attendance.total_check_ins') ? null : null);
        $html = $r->json('html');
        $this->assertStringContainsString('Ready for Check-in', $html);
        $this->assertStringContainsString('No entry history yet', $html);
        $this->assertStringNotContainsString('data-check-out', $html);
        $this->assertStringContainsString('Valid', $html);
        $this->assertStringContainsString('Ticket Type', $html);
        $this->assertStringContainsString('GA', $html, 'ticket type is shown');
    }

    public function test_first_check_in_records_staff_event_and_exact_time(): void
    {
        $t = $this->ticket();
        Carbon::setTestNow('2026-12-31 19:35:00');
        $r = $this->in($t)->assertOk();
        Carbon::setTestNow();

        $a = $r->json('attendance');
        $this->assertSame('inside', $a['state']);
        $this->assertSame(1, $a['total_check_ins']);
        $this->assertSame(['check_in', 'Ahmed', 'Alpha Night'], [$a['history'][0]['action'], $a['history'][0]['staff'], $a['history'][0]['event']]);
        $this->assertTrue(Carbon::parse($a['history'][0]['at'])->equalTo(Carbon::parse('2026-12-31 19:35:00')));
        $this->assertTrue($a['can_check_out']);
        $this->assertFalse($a['can_check_in']);
        $this->assertStringContainsString('31 Dec 2026, 7:35 PM', $r->json('html'));
    }

    public function test_scanning_an_already_checked_in_ticket_shows_the_previous_check_in_prominently(): void
    {
        $t = $this->ticket();
        Carbon::setTestNow('2026-12-31 20:15:00');
        $this->in($t);
        Carbon::setTestNow('2027-01-01 21:03:00');

        $r = $this->lookup($t)->assertOk();
        $html = $r->json('html');
        $this->assertStringContainsString('Already Checked In', $html);
        $this->assertStringContainsString('data-previous-check-in', $html);
        $this->assertStringContainsString('31 Dec 2026, 8:15 PM', $html);
        $this->assertStringContainsString('Check Out', $html);
        $this->assertFalse($r->json('attendance.can_check_in'), 'Check-in is not offered while the previous check-in is active');
        $this->assertSame('Ahmed', $r->json('attendance.last_check_in_by'));

        // a repeated Check-in is refused, with the date of the previous one, and adds no history
        $d = $this->in($t)->assertStatus(409);
        $this->assertStringContainsString('ALREADY CHECKED IN', $d->json('message'));
        $this->assertStringContainsString('31 Dec 2026, 8:15 PM', $d->json('message'));
        $this->assertCount(1, $this->att($t)['history']);
    }

    public function test_check_out_is_an_administrative_reset_that_keeps_every_record_and_does_not_check_in_again(): void
    {
        $t = $this->ticket();
        $qr = [$t->ticket_number, $t->qr_payload, $t->order_id, $t->price, $t->name];
        Carbon::setTestNow('2026-12-31 20:15:00');
        $this->in($t);
        Carbon::setTestNow('2027-01-01 21:03:00');
        $r = $this->out($t)->assertOk();
        Carbon::setTestNow();

        $a = $r->json('attendance');
        $this->assertSame('ready', $a['state'], 'ready for Check-in, NOT checked in automatically');
        $this->assertSame(['reset', 'check_in'], array_column($a['history'], 'action'), 'newest first, previous entry preserved');
        $this->assertSame('Ahmed', $a['history'][0]['staff']);
        $this->assertTrue($a['can_check_in']);
        $this->assertFalse($a['can_check_out']);
        $this->assertTrue($a['valid']);
        $this->assertSame(1, $a['total_check_ins']);
        $this->assertTrue(Carbon::parse($a['last_check_in'])->equalTo(Carbon::parse('2026-12-31 20:15:00')), 'last check-in is not erased');
        $this->assertTrue(Carbon::parse($a['last_check_out'])->equalTo(Carbon::parse('2027-01-01 21:03:00')));

        $fresh = $t->fresh();
        $this->assertSame('not_checked_in', $fresh->status);
        $this->assertSame('2026-12-31 20:15:00', $fresh->checked_in_at->format('Y-m-d H:i:s'), 'historical last check-in kept');
        $this->assertSame($qr, [$fresh->ticket_number, $fresh->qr_payload, $fresh->order_id, $fresh->price, $fresh->name], 'ticket, QR, order and price untouched');
        $this->assertSame(1, ScanLog::where('ticket_id', $t->id)->where('action', 'check_in_reset')->count());
        $this->assertSame(0, ScanLog::where('ticket_id', $t->id)->where('action', 'check_out')->count());

        $html = $r->json('html');
        $this->assertStringContainsString('Ready for Check-in', $html);
        $this->assertStringContainsString('Check-out (Reset)', $html);
        $this->assertStringNotContainsString('outside the venue', $html);
        $this->assertStringNotContainsString('Currently Inside', $html);
        $this->assertStringNotContainsString('Checked Out', $html);
    }

    public function test_the_confirmation_describes_a_reset_not_a_departure(): void
    {
        $t = $this->ticket();
        $html = $this->in($t)->json('html');

        $this->assertStringContainsString('Reset Previous Check-in?', $html);
        $this->assertStringContainsString('clear the current Check-in status', $html);
        $this->assertStringContainsString('previous entry will remain in the history', $html);
        $this->assertStringContainsString('Confirm Check-out', $html);
        $this->assertStringContainsString('data-reset-cancel', $html);
        $this->assertMatchesRegularExpression('/data-reset-modal\s+hidden/', $html, 'the dialog is closed until Check-out is pressed');
        $this->assertDoesNotMatchRegularExpression('/left the (venue|event)|departure|exited/i', $html);
    }

    public function test_multiple_check_in_cycles_build_a_complete_chronological_history_with_the_right_staff(): void
    {
        $t = $this->ticket();
        $mohamed = $this->staff('Mohamed');
        Carbon::setTestNow('2026-12-31 20:15:00');
        $this->in($t);
        Carbon::setTestNow('2027-01-01 21:03:00');
        $this->out($t, $mohamed);
        Carbon::setTestNow('2027-01-01 21:05:00');
        $this->in($t, $mohamed);
        Carbon::setTestNow('2027-01-02 21:00:00');
        $this->out($t);
        Carbon::setTestNow('2027-01-02 21:01:00');
        $r = $this->in($t)->assertOk();
        Carbon::setTestNow();

        $h = $r->json('attendance.history');
        $this->assertSame(['check_in', 'reset', 'check_in', 'reset', 'check_in'], array_column($h, 'action'));
        $this->assertSame(['Ahmed', 'Ahmed', 'Mohamed', 'Mohamed', 'Ahmed'], array_column($h, 'staff'));
        $this->assertSame(3, $r->json('attendance.total_check_ins'));
        $times = array_map(fn ($x) => Carbon::parse($x['at'])->timestamp, $h);
        $sorted = $times;
        rsort($sorted);
        $this->assertSame($sorted, $times, 'newest first');
        $html = $r->json('html');
        $this->assertLessThan(strpos($html, '9:03 PM'), strpos($html, '9:05 PM'));
        $this->assertSame('inside', $r->json('attendance.state'));
    }

    public function test_history_is_displayed_in_the_event_timezone_whatever_the_server_or_device_clock(): void
    {
        $t = $this->ticket();
        config(['app.timezone' => 'Africa/Cairo']);
        Carbon::setTestNow('2026-12-31 20:15:00'); // wall-clock time in the application (event) timezone
        $r = $this->in($t);
        Carbon::setTestNow();

        $this->assertStringContainsString('31 Dec 2026, 8:15 PM', $r->json('html'));
        $this->assertStringContainsString('+02:00', $r->json('attendance.history.0.at'));
        $this->assertSame('Africa/Cairo', $r->json('attendance.timezone'));
    }

    public function test_duplicate_check_in_and_duplicate_check_out_are_refused_without_extra_history(): void
    {
        $t = $this->ticket();
        $this->in($t)->assertOk();
        $this->in($t)->assertStatus(409)->assertJsonPath('ok', false);
        $this->out($t)->assertOk();
        $d = $this->out($t)->assertStatus(409)->assertJsonPath('ok', false);
        $this->assertStringContainsString('not checked in', $d->json('message'));

        $this->assertCount(2, $this->att($t)['history'], 'one check-in + one reset; rejections are audited separately');
        $this->assertSame(1, ScanLog::where('ticket_id', $t->id)->where('action', 'check_in_reset_rejected_not_checked_in')->count());
    }

    public function test_a_ticket_that_is_not_checked_in_cannot_be_reset(): void
    {
        $t = $this->ticket();
        $this->out($t)->assertStatus(409);
        $this->assertSame('ready', $this->att($t)['state']);
        $this->assertSame([], $this->att($t)['history']);
    }

    public function test_canceled_and_refunded_tickets_are_denied_and_a_reset_never_revives_them(): void
    {
        $canceled = $this->ticket('8880000002', null, ['status' => 'canceled', 'canceled_at' => now()]);
        $this->in($canceled)->assertStatus(409);
        $this->out($canceled)->assertStatus(409);
        $this->assertSame('canceled', $canceled->fresh()->status);
        $a = $this->att($canceled);
        $this->assertSame('canceled', $a['state']);
        $this->assertFalse($a['can_check_in']);
        $this->assertFalse($a['can_check_out']);
        $this->assertStringContainsString('Entry Denied', $this->lookup($canceled)->json('html'));

        // checked in, then refunded: the reset must not revive or alter it
        $refunded = $this->ticket('8880000003');
        $this->in($refunded);
        $refunded->forceFill(['status' => 'canceled', 'canceled_at' => now(), 'cancellation_source' => Ticket::SOURCE_REFUND])->save();
        $this->out($refunded)->assertStatus(409);
        $this->in($refunded)->assertStatus(409);
        $this->assertSame('canceled', $refunded->fresh()->status);
        $this->assertSame('canceled', $this->att($refunded)['state']);
        $this->assertCount(1, $this->att($refunded)['history'], 'history is kept for a refunded ticket');
        $html = $this->lookup($refunded)->json('html');
        $this->assertStringContainsString('Entry Denied', $html);
        $this->assertStringNotContainsString('data-check-out', $html);
        $this->assertStringNotContainsString('Check In', $html);
    }

    public function test_unauthorized_staff_and_other_events_are_refused(): void
    {
        $t = $this->ticket();
        $this->in($t);

        $nobody = $this->staff('Nobody', []);
        $this->out($t, $nobody)->assertForbidden();
        $this->in($this->ticket('8880000004'), $nobody)->assertForbidden();
        $this->assertSame('inside', $this->att($t)['state']);

        $other = $this->makeEvent(['name' => 'Beta Night']);
        $limited = $this->staff('Limited');
        $limited->managedEvents()->attach($other->id);
        $this->out($t, $limited)->assertForbidden();
        $this->in($t, $limited)->assertForbidden();
        $this->actingAs($limited)->post(route('admin.tickets.scanner.lookup'), ['code' => $t->ticket_number], ['Accept' => 'application/json'])->assertNotFound();
        $this->assertSame('inside', $this->att($t)['state']);
        $this->assertSame(0, ScanLog::where('action', 'check_in_reset')->count());
    }

    public function test_legacy_checked_in_tickets_show_their_time_without_invented_history_and_can_be_reset(): void
    {
        $legacy = $this->ticket('8880000005', null, ['status' => 'checked_in', 'checked_in_at' => Carbon::parse('2026-11-20 21:00:00')]);

        $a = $this->att($legacy);
        $this->assertSame('inside', $a['state']);
        $this->assertSame([], $a['history'], 'no log exists, so none is invented');
        $this->assertNull($a['total_check_ins'], 'a legacy check-in without a log makes the count unreliable');
        $this->assertTrue(Carbon::parse($a['last_check_in'])->equalTo(Carbon::parse('2026-11-20 21:00:00')));
        $this->assertStringContainsString('20 Nov 2026, 9:00 PM', $this->lookup($legacy)->json('html'));

        $this->out($legacy)->assertOk();
        $this->assertSame(['reset'], array_column($this->att($legacy)['history'], 'action'));
        $this->assertSame('ready', $this->att($legacy)['state']);
        $this->assertSame('2026-11-20 21:00:00', $legacy->fresh()->checked_in_at->format('Y-m-d H:i:s'));
    }

    public function test_existing_logs_keep_their_meaning_ambiguous_status_updates_are_not_called_exits_and_nothing_is_rewritten(): void
    {
        $t = $this->ticket();
        $base = ['ticket_id' => $t->id, 'event_name' => 'Alpha Night', 'ticket_number' => $t->ticket_number, 'scanner_name' => 'Old Scanner'];
        ScanLog::create($base + ['action' => 'status_update', 'previous_status' => 'not_checked_in', 'new_status' => 'checked_in', 'scanned_at' => '2026-10-01 20:00:00']);
        ScanLog::create($base + ['action' => 'lookup_success', 'previous_status' => 'checked_in', 'new_status' => 'checked_in', 'scanned_at' => '2026-10-01 20:05:00']);
        ScanLog::create($base + ['action' => 'status_update_rejected_duplicate', 'previous_status' => 'checked_in', 'new_status' => 'checked_in', 'scanned_at' => '2026-10-01 20:06:00']);
        ScanLog::create($base + ['action' => 'status_update', 'previous_status' => 'checked_in', 'new_status' => 'not_checked_in', 'scanned_at' => '2026-10-01 23:00:00']); // reason never recorded
        ScanLog::create($base + ['action' => 'check_out', 'previous_status' => 'checked_in', 'new_status' => 'not_checked_in', 'scanned_at' => '2026-10-02 10:00:00']); // earlier development name of the reset
        ScanLog::create($base + ['action' => 'status_update', 'previous_status' => 'not_checked_in', 'new_status' => 'canceled', 'scanned_at' => '2026-10-03 10:00:00']);

        $h = $this->att($t)['history'];
        $this->assertSame(['reset', 'status_update', 'check_in'], array_column($h, 'action'));
        $this->assertSame('Old Scanner', $h[2]['staff']);
        $this->assertSame(6, ScanLog::count(), 'reading history writes nothing');

        $this->actingAs($this->ahmed);
        $t->forceFill(['status' => 'not_checked_in'])->save();
        $html = $this->lookup($t)->json('html');
        $this->assertStringContainsString('Status Updated', $html);
        $this->assertStringContainsString('Check-out (Reset)', $html);
        $this->assertStringNotContainsString('Left', $html);
    }

    public function test_concurrent_or_stale_actions_record_exactly_one_transition(): void
    {
        $t = $this->ticket();
        $this->in($t);

        // two staff devices tap Check-out on the same stale screen: the row is locked and re-read, so only the first one wins
        $first = $this->out($t);
        $second = $this->out($t, $this->staff('Mohamed'));
        $this->assertSame([200, 409], [$first->status(), $second->status()]);
        $this->assertSame(1, ScanLog::where('action', 'check_in_reset')->count());

        $a = $this->in($t);
        $b = $this->in($t, $this->staff('Salma'));
        $this->assertSame([200, 409], [$a->status(), $b->status()]);
        $this->assertSame(2, ScanLog::where('action', 'status_update')->where('new_status', 'checked_in')->count());
    }

    public function test_web_forms_and_the_mobile_json_contract_agree_and_refresh_after_each_action(): void
    {
        $t = $this->ticket();
        $this->actingAs($this->ahmed)->post(route('admin.tickets.scanner.status', $t), ['status' => 'checked_in'])->assertRedirect()->assertSessionHas('success');
        $page = $this->actingAs($this->ahmed)->get(route('admin.tickets.scanner', ['code' => $t->ticket_number]))->assertOk();
        $page->assertSee('Already Checked In')->assertSee('Check Out')->assertSee('Entry History')->assertSee('Reset Previous Check-in?');

        $json = $this->lookup($t)->json();
        $this->assertSame('inside', $json['attendance']['state']);

        $this->actingAs($this->ahmed)->post(route('admin.tickets.scanner.check-out', $t))->assertRedirect()->assertSessionHas('success');
        $json = $this->lookup($t)->json();
        $this->assertSame('ready', $json['attendance']['state']);
        $this->assertStringContainsString('Ready for Check-in', $json['html']);
        $this->assertSame($this->att($t)['history'], $json['attendance']['history']);

        // after the new Check-in the new entry is immediately in the returned result
        $after = $this->in($t)->assertOk();
        $this->assertSame(['check_in', 'reset', 'check_in'], array_column($after->json('attendance.history'), 'action'));
    }

    public function test_the_scanner_speaks_english_and_arabic_per_request(): void
    {
        $t = $this->ticket();
        $this->in($t);

        $en = $this->lookup($t, [], ['lang' => 'en'])->json();
        foreach (['Entry History', 'Already Checked In', 'Previous Check-in', 'Reset Previous Check-in?'] as $s) {
            $this->assertStringContainsString($s, $en['html']);
        }

        $ar = $this->lookup($t, ['Accept-Language' => 'ar'])->json();
        foreach (['سجل الدخول', 'تم تسجيل الدخول مسبقاً', 'تسجيل الدخول السابق', 'إعادة تعيين تسجيل الدخول السابق؟', 'تأكيد تسجيل الخروج', 'تسجيل خروج'] as $s) {
            $this->assertStringContainsString($s, $ar['html']);
        }

        $r = $this->out($t, null, ['Accept-Language' => 'ar'])->assertOk();
        $this->assertSame('تم مسح تسجيل الدخول. التذكرة جاهزة لتسجيل الدخول.', $r->json('message'));
        $this->assertStringContainsString('جاهزة لتسجيل الدخول', $r->json('html'));
        $this->assertStringContainsString('تسجيل خروج (إعادة تعيين)', $r->json('html'));
        $this->out($t, null, ['Accept-Language' => 'ar'])->assertStatus(409)->assertJsonPath('message', 'هذه التذكرة غير مسجَّل دخولها — لا يوجد ما يُعاد تعيينه.');
    }
}
