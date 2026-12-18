<?php

namespace Tests\Feature\Accommodation;

use App\Models\EventTicket;
use App\Models\IssuedTicket;
use App\Models\OrderItem;
use App\Models\StayPeriod;
use App\Models\StayReservation;
use App\Models\StaySourceMapping;
use App\Models\StayUnitType;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Accommodation\StaySetup;
use Database\Seeders\AfterHoursAccommodationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\Support\PreparesAfterHours;
use Tests\Support\StayFixtures;
use Tests\TestCase;

/** Issue 1: every historical sale of the source is accounted for, by item id and verified quantity. FIXTURE data only. */
class LegacyAuditTest extends TestCase
{
    use PreparesAfterHours, RefreshDatabase;

    private array $ah;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::preventStrayRequests();
        $this->ah = StayFixtures::afterHours();
        $this->admin = $this->staffWith(['accommodation.view', 'accommodation.manage', 'accommodation.cutover'], 'ops@example.test');
    }

    private function blocking($listing): array
    {
        return app(StaySetup::class)->readiness($listing->fresh())['blocking'];
    }

    private function full($listing): int
    {
        return (int) StayPeriod::where('event_id', $listing->id)->where('key', 'full-stay')->value('id');
    }

    private function typeId($listing, string $key): int
    {
        return (int) StayUnitType::where('event_id', $listing->id)->where('key', $key)->value('id');
    }

    public function test_reconciliation_totals_before_and_after_review_and_runs_twice(): void
    {
        $listing = $this->prepareListing();
        $before = $this->cutover()->auditTotals($listing);
        // Fixture: 8 order lines / 12 units on the source (6 stay lines, 1 mixed admission line, 1 admission-only order).
        $this->assertSame(['lines' => 8, 'units' => 12], ['lines' => $before['lines'], 'units' => $before['units']]);
        $this->assertSame(['lines' => 0, 'units' => 0], $before['admission']);
        $this->assertSame(0, $before['applied_units']);

        $this->makeReady($listing, $this->admin);
        $this->reviewAll($listing, $this->admin);
        $first = $this->cutover()->applyLegacy($listing, $this->admin);
        (new AfterHoursAccommodationSeeder)->run();
        $second = $this->cutover()->applyLegacy($listing, $this->admin);
        $after = $this->cutover()->auditTotals($listing);

        $this->assertSame(6, $first['applied']);
        $this->assertSame(0, $second['applied']);
        $this->assertSame(['lines' => 8, 'units' => 12], ['lines' => $after['lines'], 'units' => $after['units']]); // nothing counted twice
        $this->assertSame(['lines' => 2, 'units' => 5], $after['admission']); // Regular ×2 (mixed order) + Early Bird ×3
        $this->assertSame(6, $after['applied_units']);
        $this->assertSame(6, StayReservation::count());
        $this->assertSame([], $this->blocking($listing));
        fwrite(STDOUT, "\n  fixture totals before: ".json_encode($before)."\n  fixture totals after:  ".json_encode($after)."\n");
    }

    public function test_a_renamed_product_without_its_old_id_keeps_its_sales_under_the_deleted_id(): void
    {
        // The organiser deleted "Tent (2 pax)" and created "Tent for two" (new id). Old sales still point at the old id.
        $oldId = $this->ah['stay']['tent']->id;
        EventTicket::whereKey($oldId)->delete();
        $new = EventTicket::create(['event_id' => $this->ah['source']->id, 'name' => 'Accommodation — Tent for two', 'price' => 1500, 'status' => 'active', 'max_per_order' => 10]);

        $listing = $this->prepareListing();
        $this->assertTrue(StaySourceMapping::where('event_id', $listing->id)->where('source_event_ticket_id', $oldId)->exists());
        $this->assertTrue(StaySourceMapping::where('event_id', $listing->id)->where('source_event_ticket_id', $new->id)->exists());
        $pending = OrderItem::where('order_id', $this->ah['orders']['pending_tent']->id)->first();
        $row = $this->cutover()->legacyItems($listing)->first(fn ($r) => $r['item']->id === $pending->id);
        $this->assertSame('unclassified', $row['state']); // never assumed from the name

        $this->makeReady($listing, $this->admin);
        StaySourceMapping::where('event_id', $listing->id)->where('source_event_ticket_id', $oldId)->update(['stay_unit_type_id' => $this->typeId($listing, 'tent')]);
        $this->reviewAll($listing, $this->admin);
        $this->cutover()->applyLegacy($listing, $this->admin);
        $this->assertSame(1, StayReservation::where('order_item_id', $pending->id)->count());
        $this->assertSame([], $this->blocking($listing));

        $retired = $this->cutover()->activate($listing, $this->admin)['retired'];
        $this->assertContains($new->id, $retired);
        $this->assertSame('inactive', $new->fresh()->status);
    }

    public function test_duplicate_names_are_separate_products_and_text_never_allocates(): void
    {
        $twin = EventTicket::create(['event_id' => $this->ah['source']->id, 'name' => 'Accommodation — Tent (2 pax)', 'price' => 1500, 'status' => 'inactive', 'max_per_order' => 10]);
        $listing = $this->prepareListing();
        $this->assertSame(2, StaySourceMapping::where('event_id', $listing->id)->whereIn('source_event_ticket_id', [$twin->id, $this->ah['stay']['tent']->id])->count());

        $this->makeReady($listing, $this->admin);
        StaySourceMapping::where('event_id', $listing->id)->whereNotNull('stay_unit_type_id')->update(['stay_period_id' => $this->full($listing)]);
        $this->cutover()->confirmProposed($listing, $this->admin);
        $this->cutover()->markRemainingAsAdmission($listing, $this->admin);
        $this->cutover()->acceptProposals($listing, $this->admin);

        // The unlinked line whose text names BOTH products is never decided by the bulk proposal.
        $orphan = OrderItem::where('order_id', $this->ah['orders']['unlinked']->id)->first();
        $row = $this->cutover()->legacyItems($listing)->first(fn ($r) => $r['item']->id === $orphan->id);
        $this->assertSame('orphan', $row['state']);
        $this->assertNull($row['decision']);
        $this->assertTrue(collect($this->blocking($listing))->contains(fn ($b) => str_contains($b, 'no reviewed decision')));

        // An explicit, reasoned decision is required, with an explicit unit type.
        try {
            $this->cutover()->saveDecisions($listing, [$orphan->id => ['decision' => 'import', 'stay_period_id' => $this->full($listing), 'reason' => 'paid, checked']], $this->admin);
            $this->fail('An unlinked line must not be imported without an explicit unit type.');
        } catch (ValidationException) {
        }
        $this->cutover()->saveDecisions($listing, [$orphan->id => ['decision' => 'import', 'stay_unit_type_id' => $this->typeId($listing, 'tent'), 'stay_period_id' => $this->full($listing), 'reason' => 'Receipt checked']], $this->admin);
        $this->assertSame(1, \App\Models\StayActivity::where('action', 'legacy_decision')->where('properties->order_item_id', $orphan->id)->count());
    }

    public function test_admission_only_and_mixed_orders_count_each_item_once_and_stay_untouched(): void
    {
        $listing = $this->prepareListing();
        $this->makeReady($listing, $this->admin);
        $this->reviewAll($listing, $this->admin);
        $before = Ticket::orderBy('id')->get()->toArray();
        $this->cutover()->applyLegacy($listing, $this->admin);

        $ids = $this->cutover()->legacyItems($listing)->map(fn ($r) => $r['item']->id);
        $this->assertSame($ids->unique()->count(), $ids->count());
        $regular = OrderItem::where('order_id', $this->ah['orders']['mixed']->id)->where('event_ticket_id', $this->ah['ordinary'][1]->id)->first();
        $large = OrderItem::where('order_id', $this->ah['orders']['mixed']->id)->where('event_ticket_id', $this->ah['stay']['large']->id)->first();
        $this->assertNotContains($regular->id, $ids->all());
        $this->assertContains($large->id, $ids->all());
        $this->assertSame(0, StayReservation::where('order_item_id', $regular->id)->count());
        $this->assertSame(1, StayReservation::where('order_item_id', $large->id)->count());
        $this->assertSame(0, StayReservation::where('order_id', $this->ah['orders']['party_only']->id)->count());
        $this->assertSame($before, Ticket::orderBy('id')->get()->toArray());
        // Normal ticket sales stay open throughout.
        foreach ($this->ah['ordinary'] as $t) {
            $this->assertSame('active', $t->fresh()->status);
        }
    }

    public function test_a_partial_refund_of_one_of_two_tents_imports_one_and_an_unproven_one_needs_a_recorded_quantity(): void
    {
        $proven = StayFixtures::order($this->ah['source'], 'partially_refunded', [[$this->ah['stay']['tent'], 2]]);
        Ticket::where('order_id', $proven->id)->orderBy('id')->first()->forceFill(['status' => 'canceled', 'cancellation_source' => Ticket::SOURCE_REFUND])->saveQuietly();
        $unproven = StayFixtures::order($this->ah['source'], 'partially_refunded', [[$this->ah['stay']['tent'], 2]]);
        $listing = $this->prepareListing();
        $this->makeReady($listing, $this->admin);
        StaySourceMapping::where('event_id', $listing->id)->whereNotNull('stay_unit_type_id')->update(['stay_period_id' => $this->full($listing)]);
        $this->cutover()->confirmProposed($listing, $this->admin);
        $this->cutover()->markRemainingAsAdmission($listing, $this->admin);

        $pi = OrderItem::where('order_id', $proven->id)->first();
        $ui = OrderItem::where('order_id', $unproven->id)->first();
        $rows = $this->cutover()->legacyItems($listing)->keyBy(fn ($r) => $r['item']->id);
        $this->assertSame(1, $rows[$pi->id]['entitled']);
        $this->assertNull($rows[$ui->id]['entitled']);
        $this->assertSame('review', $rows[$ui->id]['proposed']);

        try {
            $this->cutover()->saveDecisions($listing, [$ui->id => ['decision' => 'import']], $this->admin);
            $this->fail('An unproven quantity must be recorded.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('cannot be proven', collect($e->errors())->flatten()->first());
        }
        try {
            $this->cutover()->saveDecisions($listing, [$ui->id => ['decision' => 'import', 'quantity' => 1]], $this->admin);
            $this->fail('A recorded quantity needs a reason.');
        } catch (ValidationException) {
        }
        $this->cutover()->saveDecisions($listing, [$pi->id => ['decision' => 'import'], $ui->id => ['decision' => 'import', 'quantity' => 1, 'reason' => 'Refund of 1 tent confirmed with the customer (ref R-1)']], $this->admin);
        $this->cutover()->applyLegacy($listing, $this->admin);

        $this->assertSame(1, StayReservation::where('order_item_id', $pi->id)->count());
        $this->assertSame(1, StayReservation::where('order_item_id', $ui->id)->count());
        $this->assertSame([1], StayReservation::where('order_item_id', $ui->id)->pluck('unit_index')->all());
    }

    public function test_an_order_refunded_between_review_and_apply_is_not_imported_and_blocks(): void
    {
        $listing = $this->prepareListing();
        $this->makeReady($listing, $this->admin);
        $this->reviewAll($listing, $this->admin);
        $this->ah['orders']['paid_hut']->forceFill(['status' => 'refunded'])->saveQuietly();

        $out = $this->cutover()->applyLegacy($listing, $this->admin);
        $item = $this->ah['orders']['paid_hut']->items()->first();
        $this->assertSame(0, StayReservation::where('order_item_id', $item->id)->count());
        $this->assertTrue(collect($out['conflicts'])->contains(fn ($c) => str_contains($c, '#'.$item->id) && str_contains($c, 'changed since it was reviewed')));
    }

    public function test_a_changed_product_and_a_new_unknown_product_block_activation_under_lock(): void
    {
        $listing = $this->prepareListing();
        $this->makeReady($listing, $this->admin);
        $this->reviewAll($listing, $this->admin);
        $this->cutover()->applyLegacy($listing, $this->admin);
        $this->assertSame([], $this->blocking($listing));

        $this->ah['stay']['tent']->update(['price' => 1700]);
        $this->assertTrue(collect($this->blocking($listing))->contains(fn ($b) => str_contains($b, 'changed after review')));
        $this->ah['stay']['tent']->update(['price' => 1500]);
        $this->assertSame([], $this->blocking($listing));

        EventTicket::create(['event_id' => $this->ah['source']->id, 'name' => 'Sunrise Pass', 'price' => 400, 'status' => 'active', 'max_per_order' => 4]);
        try {
            $this->cutover()->activate($listing, $this->admin);
            $this->fail('A product created after the review must block activation.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('new since the review', collect($e->errors())->flatten()->implode(' '));
        }
        $this->assertSame('draft', $listing->fresh()->status);
        $this->assertSame('active', $this->ah['stay']['hut']->fresh()->status);
    }

    public function test_a_line_sold_on_the_source_from_another_events_product_is_flagged(): void
    {
        $other = \App\Models\Event::create(['name' => 'Other', 'slug' => 'other-ev', 'event_date' => '2026-11-01', 'event_time' => '20:00:00', 'location' => 'X', 'description' => '', 'status' => 'active', 'requires_booking_approval' => false]);
        $foreign = EventTicket::create(['event_id' => $other->id, 'name' => 'Accommodation — Hut (2–3 pax)', 'price' => 2000, 'status' => 'active', 'max_per_order' => 10]);
        $order = StayFixtures::order($this->ah['source'], 'paid', [[$foreign, 1]]);
        $listing = $this->prepareListing();
        $row = $this->cutover()->legacyItems($listing)->first(fn ($r) => $r['item']->order_id === $order->id);

        $this->assertSame('mismatch', $row['state']);
        $this->assertSame('review', $row['proposed']);
    }

    public function test_the_dry_run_stays_read_only_after_a_review(): void
    {
        $listing = $this->prepareListing();
        $this->makeReady($listing, $this->admin);
        $this->reviewAll($listing, $this->admin);
        EventTicket::create(['event_id' => $this->ah['source']->id, 'name' => 'Accommodation — Dome', 'price' => 900, 'status' => 'active', 'max_per_order' => 4]);
        $count = fn () => collect(DB::select("select name from sqlite_master where type = 'table' and name not like 'sqlite_%'"))->mapWithKeys(fn ($t) => [$t->name => DB::table($t->name)->count()])->all();

        $before = $count();
        $report = $this->cutover()->prepare('after-hours', null, true);
        $this->assertSame($before, $count());
        $this->assertTrue(collect($report['created'])->contains(fn ($c) => str_contains($c, 'Dome')));
    }

    public function test_the_review_screen_renders_the_audit(): void
    {
        $cabin = EventTicket::create(['event_id' => $this->ah['source']->id, 'name' => 'Cabin X', 'price' => 1800, 'status' => 'active', 'max_per_order' => 10]);
        StayFixtures::order($this->ah['source'], 'paid', [[$cabin, 1]]);
        EventTicket::whereKey($cabin->id)->delete();
        $listing = $this->prepareListing();

        $this->actingAs($this->admin)->get(route('admin.accommodation.review', $listing))->assertOk()
            ->assertSee('Deleted product')->assertSee('No product link')->assertSee('Classify its product first')->assertSee('lines / ');
    }
}
