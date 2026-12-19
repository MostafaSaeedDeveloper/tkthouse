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

    /** Event B with an ACTIVE Hut product, its own ordinary sales, and one old After Hours line that wrongly references B's product. */
    private function foreignSetup(): array
    {
        $b = \App\Models\Event::create(['name' => 'Event B', 'slug' => 'event-b', 'event_date' => '2026-11-01', 'event_time' => '20:00:00', 'location' => 'X', 'description' => '', 'status' => 'active', 'requires_booking_approval' => false]);
        $hutB = EventTicket::create(['event_id' => $b->id, 'name' => 'Accommodation — Hut (2–3 pax)', 'price' => 2000, 'status' => 'active', 'max_per_order' => 10]);
        $bSales = [StayFixtures::order($b, 'paid', [[$hutB, 2]]), StayFixtures::order($b, 'pending_payment', [[$hutB, 1]])];
        $wrong = StayFixtures::order($this->ah['source'], 'paid', [[$hutB, 1]]);

        return [$b, $hutB, $bSales, $wrong];
    }

    private function assertBPurchasable(\App\Models\Event $b, EventTicket $hutB, string $when): void
    {
        $cart = rtrim(strtr(base64_encode(json_encode([['ticket_id' => $hutB->id, 'qty' => 1]])), '+/', '-_'), '=');
        $units = app(\App\Services\Checkout\CheckoutSelection::class)->fromEncodedCart($b->fresh(), $cart)['units'];
        $this->assertCount(1, $units, "B's Hut must stay purchasable ($when)");
        $this->assertNotContains($hutB->id, StaySourceMapping::retiredTicketIds(), "B's Hut must never be retired ($when)");
        $this->assertSame('active', $hutB->fresh()->status, "B's Hut keeps its exact status ($when)");
    }

    public function test_another_events_product_never_becomes_an_after_hours_offer_through_the_whole_cutover(): void
    {
        [$b, $hutB, $bSales, $wrong] = $this->foreignSetup();
        $ahStay = collect($this->ah['stay'])->map(fn ($t) => $t->id)->sort()->values()->all();

        // Preparation: no mapping is ever created for B's product; the inconsistent line is reported.
        $report = $this->cutover()->prepare('after-hours', null, false);
        $listing = $this->listing();
        $this->assertFalse(StaySourceMapping::where('event_id', $listing->id)->where('source_event_ticket_id', $hutB->id)->exists(), 'prepare mapped a foreign product');
        $this->assertNotContains($hutB->id, collect($report['products'])->pluck('id')->all());
        $this->assertTrue(collect($report['warnings'])->contains(fn ($w) => str_contains($w, '#'.$hutB->id) && str_contains($w, 'Event B')));
        $this->assertBPurchasable($b, $hutB, 'after preparation');

        // The inconsistent After Hours line stays visible for an explicit decision, with the evidence; B's own sales are not counted.
        $rows = $this->cutover()->legacyItems($listing);
        $row = $rows->first(fn ($r) => $r['item']->order_id === $wrong->id);
        $this->assertSame('mismatch', $row['state']);
        $this->assertSame('review', $row['proposed']);
        $this->assertStringContainsString('Event B', $row['basis_text']);
        foreach ($bSales as $o) {
            $this->assertFalse($rows->contains(fn ($r) => $r['item']->order_id === $o->id), 'B\'s own sales were counted in the After Hours review');
        }
        $this->assertSame(['lines' => 9, 'units' => 13], array_intersect_key($this->cutover()->auditTotals($listing), ['lines' => 0, 'units' => 0]));

        // Bulk confirmation and bulk admission classification never touch it, and it is NOT silently excluded as admission.
        $this->makeReady($listing, $this->admin);
        $this->reviewAll($listing, $this->admin); // includes an explicit, reasoned decision for the mismatched line
        $this->assertFalse(StaySourceMapping::where('source_event_ticket_id', $hutB->id)->exists());
        $after = $this->cutover()->legacyItems($listing)->first(fn ($r) => $r['item']->order_id === $wrong->id);
        $this->assertNotNull($after, 'the mismatched line disappeared from the review');
        $this->assertSame(['lines' => 2, 'units' => 5], $this->cutover()->auditTotals($listing)['admission']);
        $this->assertSame('import', $after['decision']->decision);
        $this->assertNotEmpty($after['decision']->reason);

        // Manual classification through the dashboard cannot map it either (no row is offered; a forged row id is refused).
        $this->actingAs($this->admin)->post(route('admin.accommodation.review.action', $listing), ['action' => 'mappings', 'mappings' => [999999 => ['status' => 'confirmed']]])
            ->assertSessionHasErrors('mappings');
        $this->assertBPurchasable($b, $hutB, 'after review');

        // Apply and activation: only the three After Hours products are retired.
        $this->cutover()->applyLegacy($listing, $this->admin);
        $this->assertSame([], $this->blocking($listing));
        $retired = $this->cutover()->activate($listing, $this->admin)['retired'];
        sort($retired);
        $this->assertSame($ahStay, $retired);
        $this->assertBPurchasable($b, $hutB, 'after activation');

        // Rollback with restore (nothing protected): exactly the After Hours products come back; B untouched.
        StayReservation::query()->update(['status' => StayReservation::CANCELLED]);
        $this->ah['orders']['pending_tent']->forceFill(['status' => 'expired'])->saveQuietly(); // nothing is still being paid for
        $out = $this->cutover()->rollback($listing->fresh(), $this->admin, true);
        $restored = $out['restored'];
        sort($restored);
        $this->assertSame($ahStay, $restored);
        $this->assertBPurchasable($b, $hutB, 'after rollback');
        $this->assertSame([], StaySourceMapping::retiredTicketIds());
    }

    public function test_an_existing_foreign_mapping_or_an_ownership_change_blocks_every_sale_status_change_until_resolved(): void
    {
        [$b, $hutB] = $this->foreignSetup();
        $listing = $this->prepareListing();
        $this->makeReady($listing, $this->admin);
        $this->reviewAll($listing, $this->admin);
        $this->cutover()->applyLegacy($listing, $this->admin);
        // A mapping an earlier version created for B's product (confirmed, with a unit type).
        $foreign = StaySourceMapping::create(['event_id' => $listing->id, 'source_event_id' => $this->ah['source']->id, 'source_event_ticket_id' => $hutB->id,
            'stay_unit_type_id' => $this->typeId($listing, 'hut'), 'stay_period_id' => $this->full($listing), 'status' => 'confirmed', 'snapshot' => ['name' => $hutB->name], 'source_fingerprint' => 'x']);

        $this->assertTrue(collect($this->blocking($listing))->contains(fn ($m) => str_contains($m, '#'.$hutB->id) && str_contains($m, 'Event B')));
        try {
            $this->cutover()->saveMappings($listing, [$foreign->id => ['status' => 'confirmed', 'stay_unit_type_id' => $this->typeId($listing, 'hut'), 'stay_period_id' => $this->full($listing), 'acknowledge' => '1']], $this->admin);
            $this->fail('Saving a foreign mapping must be refused.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('belongs to Event B', collect($e->errors())->flatten()->first());
        }
        try {
            $this->cutover()->activate($listing, $this->admin);
            $this->fail('Activation must refuse while a foreign mapping exists.');
        } catch (ValidationException) {
        }
        $this->assertSame('draft', $listing->fresh()->status);
        $this->assertBPurchasable($b, $hutB, 'after refused activation');
        foreach ($this->ah['stay'] as $t) {
            $this->assertSame('active', $t->fresh()->status, 'no After Hours product status changed on a refused activation');
        }

        // Resolution: the foreign mapping is released (audited); then the cutover proceeds and retires only After Hours products.
        $this->assertSame(1, $this->cutover()->releaseForeignMappings($listing, $this->admin));
        $this->assertFalse(StaySourceMapping::whereKey($foreign->id)->exists());
        $this->assertSame(1, \App\Models\StayActivity::where('action', 'foreign_mapping_released')->count());
        $this->assertSame([], $this->blocking($listing));

        // An After Hours product moved to Event B after review: ownership is re-checked under lock at activation.
        $this->ah['stay']['large']->forceFill(['event_id' => $b->id])->saveQuietly();
        try {
            $this->cutover()->activate($listing, $this->admin);
            $this->fail('Activation must refuse a mapped product that now belongs to another event.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('belongs to Event B', collect($e->errors())->flatten()->implode(' '));
        }
        $this->assertSame('active', $this->ah['stay']['large']->fresh()->status);
        $this->assertSame('active', $this->ah['stay']['hut']->fresh()->status);
        $this->assertSame([], StaySourceMapping::retiredTicketIds());
    }

    public function test_a_retired_foreign_mapping_from_an_earlier_version_never_blocks_b_at_checkout_and_is_not_restored_blindly(): void
    {
        [$b, $hutB] = $this->foreignSetup();
        $listing = $this->prepareListing();
        // As an earlier version would have left it: retired, B's product switched inactive.
        $m = StaySourceMapping::create(['event_id' => $listing->id, 'source_event_id' => $this->ah['source']->id, 'source_event_ticket_id' => $hutB->id,
            'status' => 'confirmed', 'snapshot' => [], 'source_fingerprint' => 'x', 'retired_at' => now(), 'status_before_retire' => 'active']);

        $this->assertNotContains($hutB->id, StaySourceMapping::retiredTicketIds(), 'a foreign retirement marker must not refuse B at checkout');
        $hutB->forceFill(['status' => 'inactive'])->saveQuietly();
        $listing->forceFill(['status' => 'active'])->save();
        $out = $this->cutover()->rollback($listing->fresh(), $this->admin, true);
        $this->assertSame([], $out['restored']);
        $this->assertStringContainsString('Event B', (string) $out['restore_refused']);
        $this->assertSame('inactive', $hutB->fresh()->status, 'rollback must not change B without a resolution');

        // The resolution gives B back the status it had before the old retirement, with an audit entry.
        $this->cutover()->releaseForeignMappings($listing, $this->admin);
        $this->assertBPurchasable($b, $hutB, 'after resolution');
        $this->assertFalse(StaySourceMapping::whereKey($m->id)->exists());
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
