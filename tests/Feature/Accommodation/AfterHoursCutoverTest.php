<?php

namespace Tests\Feature\Accommodation;

use App\Models\Event;
use App\Models\EventTicket;
use App\Models\IssuedTicket;
use App\Models\StayLegacyDecision;
use App\Models\StayPeriod;
use App\Models\StayRate;
use App\Models\StayReservation;
use App\Models\StaySourceMapping;
use App\Models\StayUnit;
use App\Models\StayUnitType;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Accommodation\StayCutover;
use App\Services\Accommodation\StaySetup;
use Database\Seeders\AfterHoursAccommodationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\Support\StayFixtures;
use Tests\TestCase;

/**
 * After Hours reconciliation on FIXTURE data (invented orders, buyers, stock and times; see StayFixtures).
 * Dry run, idempotent preparation, reviewed mapping + decisions, apply, activation, rollback.
 */
class AfterHoursCutoverTest extends TestCase
{
    use RefreshDatabase;

    private array $ah;
    private StayCutover $cut;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::preventStrayRequests();
        $this->ah = StayFixtures::afterHours();
        $this->cut = app(StayCutover::class);
        $this->admin = tap(User::factory()->create(['email' => 'ops@example.test']), fn ($u) => $u->givePermissionTo(['accommodation.view', 'accommodation.manage', 'accommodation.cutover']));
    }

    /** Row count of every table: the dry run must not change any of them. */
    private function snapshot(): array
    {
        return collect(DB::select("select name from sqlite_master where type = 'table' and name not like 'sqlite_%'"))
            ->mapWithKeys(fn ($t) => [$t->name => DB::table($t->name)->count()])->all();
    }

    private function listing(): Event
    {
        return Event::where('setup_key', config('accommodation.after_hours.setup_key'))->firstOrFail();
    }

    /** The organiser decisions (illustrative test values only), entered as the review screens would. */
    private function makeReady(Event $listing): void
    {
        foreach (StayPeriod::where('event_id', $listing->id)->get() as $p) {
            $p->update(['starts_at' => $p->start_date->format('Y-m-d').' 14:00:00', 'ends_at' => $p->end_date->format('Y-m-d').' 12:00:00', 'is_confirmed' => true, 'sales_status' => 'open']);
        }
        foreach (StayUnitType::where('event_id', $listing->id)->get() as $t) {
            $t->update(['status' => 'on_sale', 'inventory_target' => 10]);
            app(StaySetup::class)->generateUnits($t, 10, $this->admin);
            foreach (StayPeriod::where('event_id', $listing->id)->get() as $p) {
                StayRate::updateOrCreate(['stay_unit_type_id' => $t->id, 'stay_period_id' => $p->id], ['event_id' => $listing->id, 'amount' => 1000, 'currency' => 'EGP', 'is_enabled' => true, 'is_suggested' => false]);
            }
        }
    }

    private function reviewAll(Event $listing): void
    {
        $full = StayPeriod::where('event_id', $listing->id)->where('key', 'full-stay')->firstOrFail();
        StaySourceMapping::where('event_id', $listing->id)->update(['stay_period_id' => $full->id]);
        $this->assertSame(3, $this->cut->confirmProposed($listing, $this->admin));
        $this->cut->acceptProposals($listing, $this->admin);
        // Lines the system will not decide alone: the partial refund and the text-only (unlinked) line.
        $rest = $this->cut->legacyItems($listing)->filter(fn ($r) => ! $r['decision'] && $r['category'] !== 'closed');
        $this->cut->saveDecisions($listing, $rest->mapWithKeys(fn ($r) => [$r['item']->id => ['decision' => 'import']])->all(), $this->admin);
    }

    public function test_the_dry_run_writes_nothing_and_reports_what_would_be_created(): void
    {
        $before = $this->snapshot();
        $report = $this->cut->prepare('after-hours', null, true);
        $this->assertSame($before, $this->snapshot());

        $this->assertSame([], $report['blocked']);
        $this->assertCount(3, $report['candidates']); // ordinary tickets are not candidates
        $this->assertSame(10, $report['totals']['created']); // listing + 3 types + 3 periods + 3 mappings

        $this->artisan('accommodation:after-hours', ['--dry-run' => true, '--source' => 'after-hours'])->assertSuccessful();
        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_missing_or_wrong_source_is_refused_without_writes(): void
    {
        $before = $this->snapshot();
        $this->assertNotEmpty($this->cut->prepare('no-such-event', null, false)['blocked']);
        $this->assertSame($before, $this->snapshot());

        $this->ah['source']->update(['name' => 'Another Party']); // identity check: slug matches, name does not
        $before = $this->snapshot();
        $this->assertNotEmpty($this->cut->prepare('after-hours', null, false)['blocked']);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_preparation_creates_a_draft_and_is_idempotent_and_keeps_edits(): void
    {
        (new AfterHoursAccommodationSeeder)->run();
        $listing = $this->listing();
        $this->assertSame('draft', $listing->status);
        $this->assertTrue($listing->isAccommodation());
        $this->assertSame(['Night 1', 'Night 2', 'Full stay'], StayPeriod::where('event_id', $listing->id)->orderBy('sort_order')->pluck('name')->all());
        $this->assertTrue(StayPeriod::where('event_id', $listing->id)->get()->every(fn ($p) => ! $p->is_confirmed && ! $p->hasTimes()));
        $this->assertSame(['Hut', 'Tent', 'Large Tent'], StayUnitType::where('event_id', $listing->id)->orderBy('sort_order')->pluck('name')->all());
        // Stock and rates are organiser decisions: none are invented (max per order is not inventory).
        $this->assertSame(0, StayUnit::where('event_id', $listing->id)->count());
        $this->assertSame(0, StayRate::where('event_id', $listing->id)->where('is_suggested', false)->count());
        $this->assertTrue(StayUnitType::where('event_id', $listing->id)->get()->every(fn ($t) => $t->inventory_target === null));
        $this->assertSame(3, StaySourceMapping::where('event_id', $listing->id)->where('status', 'proposed')->count());

        StayUnitType::where('event_id', $listing->id)->where('key', 'hut')->update(['name' => 'Beach Hut']);
        $counts = $this->snapshot();
        (new AfterHoursAccommodationSeeder)->run();
        $report = $this->cut->prepare('after-hours', null, false);

        $this->assertSame(0, $report['totals']['created']);
        $this->assertSame(1, Event::where('setup_key', config('accommodation.after_hours.setup_key'))->count());
        $this->assertSame('Beach Hut', StayUnitType::where('event_id', $listing->id)->where('key', 'hut')->value('name'));
        $this->assertSame(collect($counts)->except(['stay_activity', 'activity_log'])->all(), collect($this->snapshot())->except(['stay_activity', 'activity_log'])->all());
        // The source event and its products are untouched.
        $this->assertSame('active', $this->ah['source']->fresh()->status);
        $this->assertTrue(EventTicket::where('event_id', $this->ah['source']->id)->get()->every(fn ($t) => $t->status === 'active'));
    }

    public function test_reviewed_cutover_imports_stays_retires_only_mapped_offers_and_leaves_tickets_untouched(): void
    {
        $this->cut->prepare('after-hours', null, false);
        $listing = $this->listing();
        $ticketsBefore = Ticket::orderBy('id')->get(['id', 'status', 'qr_payload', 'ticket_number', 'checked_in_at'])->toArray();
        $issuedBefore = IssuedTicket::orderBy('id')->get(['id', 'uuid', 'ticket_number'])->toArray();

        // Activation is refused while anything is unreviewed.
        $this->assertNotEmpty(app(StaySetup::class)->readiness($listing)['blocking']);
        $this->makeReady($listing);
        try {
            $this->cut->activate($listing, $this->admin);
            $this->fail('Activation must be refused before the review.');
        } catch (ValidationException) {
        }

        $this->reviewAll($listing);
        $applied = $this->cut->applyLegacy($listing, $this->admin);
        $this->assertSame([], $applied['conflicts']);
        // paid hut 2 + partial hut 1 + pending tent 1 + unlinked tent 1 + mixed large 1; refunded large skipped.
        $this->assertSame(6, $applied['applied']);
        $this->assertSame(0, StayReservation::where('order_id', $this->ah['orders']['refunded_large']->id)->count());
        $this->assertSame(StayReservation::HELD, StayReservation::where('order_id', $this->ah['orders']['pending_tent']->id)->value('status'));
        $this->assertSame(0, StayReservation::where('order_id', $this->ah['orders']['party_only']->id)->count());

        // Apply again: nothing more.
        $this->assertSame(0, $this->cut->applyLegacy($listing, $this->admin)['applied']);

        $result = $this->cut->activate($listing, $this->admin);
        $this->assertEqualsCanonicalizing(collect($this->ah['stay'])->pluck('id')->all(), $result['retired']);
        $this->assertSame('active', $listing->fresh()->status);
        foreach ($this->ah['stay'] as $t) {
            $this->assertSame('inactive', $t->fresh()->status);
        }
        foreach ($this->ah['ordinary'] as $t) {
            $this->assertSame('active', $t->fresh()->status); // unrelated products untouched
        }
        $this->assertSame([], $this->cut->drift($listing));

        // Every old admission ticket and QR is exactly as before; no new message went out for imported stays.
        $this->assertSame($ticketsBefore, Ticket::orderBy('id')->get(['id', 'status', 'qr_payload', 'ticket_number', 'checked_in_at'])->toArray());
        $this->assertSame($issuedBefore, IssuedTicket::orderBy('id')->get(['id', 'uuid', 'ticket_number'])->toArray());
        Mail::assertNothingSent();

        // The retired old offer can no longer be bought through the existing checkout.
        $this->get(route('front.checkout', ['event' => $this->ah['source']->id, 'cart' => rtrim(strtr(base64_encode(json_encode([['ticket_id' => $this->ah['stay']['hut']->id, 'qty' => 1]])), '+/', '-_'), '=')]))
            ->assertRedirect()->assertSessionHas('error');

        // Rollback pauses and restores the old offers; no stay data is deleted.
        $reservations = StayReservation::count();
        $out = $this->cut->rollback($listing, $this->admin, true);
        $this->assertCount(3, $out['restored']);
        $this->assertNotNull($listing->fresh()->stay_sales_paused_at);
        $this->assertFalse($listing->fresh()->staySalesOpen());
        $this->assertSame($reservations, StayReservation::count());
        foreach ($this->ah['stay'] as $t) {
            $this->assertSame('active', $t->fresh()->status);
        }
    }

    public function test_a_decision_on_an_applied_line_cannot_be_silently_changed(): void
    {
        $this->cut->prepare('after-hours', null, false);
        $listing = $this->listing();
        $this->makeReady($listing);
        $this->reviewAll($listing);
        $this->cut->applyLegacy($listing, $this->admin);

        $item = $this->ah['orders']['paid_hut']->items()->first();
        $this->expectException(ValidationException::class);
        $this->cut->saveDecisions($listing, [$item->id => ['decision' => 'skip']], $this->admin);
    }

    public function test_closed_orders_are_never_imported(): void
    {
        $this->cut->prepare('after-hours', null, false);
        $listing = $this->listing();
        $this->makeReady($listing);
        $this->reviewAll($listing);
        $item = $this->ah['orders']['refunded_large']->items()->first();

        $this->assertSame('skip', StayLegacyDecision::where('order_item_id', $item->id)->value('decision'));
        $this->expectException(ValidationException::class);
        $this->cut->saveDecisions($listing, [$item->id => ['decision' => 'import']], $this->admin);
    }

    public function test_the_book_accommodation_link_shows_only_while_booking_is_open(): void
    {
        $this->cut->prepare('after-hours', null, false);
        $listing = $this->listing();

        $this->get('/events/after-hours')->assertOk()->assertDontSee('Book accommodation');
        $this->makeReady($listing);
        $this->reviewAll($listing);
        $this->cut->applyLegacy($listing, $this->admin);
        $this->cut->activate($listing, $this->admin);
        $this->get('/events/after-hours')->assertOk()->assertSee('Book accommodation');

        app(StaySetup::class)->pause($listing->fresh(), $this->admin);
        $this->get('/events/after-hours')->assertOk()->assertDontSee('Book accommodation');
    }

    public function test_command_write_steps_require_an_authorised_actor(): void
    {
        $this->cut->prepare('after-hours', null, false);
        $nobody = User::factory()->create(['email' => 'nobody@example.test']);

        $this->artisan('accommodation:after-hours', ['--activate' => true, '--actor' => $nobody->email])->assertFailed();
        $this->artisan('accommodation:after-hours', ['--report' => true])->assertSuccessful();
        $this->assertSame('draft', $this->listing()->status);
    }
}
