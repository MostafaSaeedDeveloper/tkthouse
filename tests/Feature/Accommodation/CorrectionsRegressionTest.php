<?php

namespace Tests\Feature\Accommodation;

use App\Models\EventTicket;
use App\Models\OrderItem;
use App\Models\StayLegacyDecision;
use App\Models\StayReservation;
use App\Models\StayUnitType;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Accommodation\StayInventory;
use App\Services\Accommodation\StaySetup;
use App\Services\Accommodation\StayVoucher;
use App\Services\Events\EventTicketSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\Support\PreparesAfterHours;
use Tests\Support\StayFixtures;
use Tests\TestCase;

/**
 * Regression tests for the corrections requested before After Hours goes live. Each test reproduces one reported case
 * (fixture data only). Run against the previous implementation first: see docs/accommodation/README.md, "Corrections".
 */
class CorrectionsRegressionTest extends TestCase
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

    /* ---------------------------------------------------------------- 1. every historical sale */

    public function test_1a_a_paid_sale_of_a_deleted_product_is_not_silently_dropped(): void
    {
        $cabin = EventTicket::create(['event_id' => $this->ah['source']->id, 'name' => 'Accommodation — Cabin (2 pax)', 'price' => 1800, 'status' => 'active', 'max_per_order' => 10]);
        StayFixtures::order($this->ah['source'], 'paid', [[$cabin, 1]]);
        EventTicket::whereKey($cabin->id)->delete(); // the product row is gone; the sale still points at its old id

        $listing = $this->prepareListing();
        $this->makeReady($listing, $this->admin);
        $this->reviewAll($listing, $this->admin);
        $this->cutover()->applyLegacy($listing, $this->admin);

        $this->assertNotEmpty($this->blocking($listing), 'A paid stay obligation on a deleted product must block activation until reviewed.');
    }

    public function test_1b_a_stay_product_without_a_recognisable_name_is_reviewed(): void
    {
        $bungalow = EventTicket::create(['event_id' => $this->ah['source']->id, 'name' => 'Island Bungalow (2 pax)', 'price' => 1800, 'status' => 'active', 'max_per_order' => 10]);
        StayFixtures::order($this->ah['source'], 'paid', [[$bungalow, 1]]);

        $listing = $this->prepareListing();
        $this->makeReady($listing, $this->admin);
        // The reviewer confirms only what the name matcher proposed...
        $full = \App\Models\StayPeriod::where('event_id', $listing->id)->where('key', 'full-stay')->first();
        \App\Models\StaySourceMapping::where('event_id', $listing->id)->whereNotNull('stay_unit_type_id')->update(['stay_period_id' => $full->id]);
        $this->cutover()->confirmProposed($listing, $this->admin);
        $this->cutover()->acceptProposals($listing, $this->admin);

        // ...and an unclassified product with paid sales must still block.
        $this->assertTrue(collect($this->blocking($listing))->contains(fn ($b) => str_contains($b, 'classified') || str_contains($b, 'Bungalow') || str_contains($b, '#'.$bungalow->id)),
            'Blocking reasons: '.json_encode($this->blocking($listing)));
    }

    public function test_1c_an_unlinked_line_with_inexact_text_is_still_audited(): void
    {
        $order = StayFixtures::order($this->ah['source'], 'paid', [[$this->ah['stay']['hut'], 1]], unlink: true);
        OrderItem::where('order_id', $order->id)->update(['ticket_name' => 'After Hours - accommodation hut 2-3 pax']);

        $listing = $this->prepareListing();
        $item = OrderItem::where('order_id', $order->id)->first();
        $this->assertTrue($this->cutover()->legacyItems($listing)->contains(fn ($r) => $r['item']->id === $item->id), 'The unlinked line is missing from the review.');
    }

    public function test_1d_a_partial_quantity_refund_imports_only_the_remaining_entitlement(): void
    {
        $order = StayFixtures::order($this->ah['source'], 'partially_refunded', [[$this->ah['stay']['tent'], 2]]);
        Ticket::where('order_id', $order->id)->orderBy('id')->first()->forceFill(['status' => 'canceled', 'cancellation_source' => Ticket::SOURCE_REFUND])->saveQuietly();
        $item = OrderItem::where('order_id', $order->id)->first();

        $listing = $this->prepareListing();
        $this->makeReady($listing, $this->admin);
        $this->reviewAll($listing, $this->admin);
        $this->cutover()->applyLegacy($listing, $this->admin);

        $this->assertSame(1, StayReservation::where('order_item_id', $item->id)->whereIn('status', StayReservation::BLOCKING)->count());
    }

    public function test_1e_an_unprovable_partial_refund_is_never_imported_in_full(): void
    {
        // Partially refunded by amount only: nothing says which units are still owed.
        $order = StayFixtures::order($this->ah['source'], 'partially_refunded', [[$this->ah['stay']['large'], 2]]);
        $item = OrderItem::where('order_id', $order->id)->first();
        $listing = $this->prepareListing();
        $this->makeReady($listing, $this->admin);
        $full = \App\Models\StayPeriod::where('event_id', $listing->id)->where('key', 'full-stay')->first();
        \App\Models\StaySourceMapping::where('event_id', $listing->id)->update(['stay_period_id' => $full->id]);
        $this->cutover()->confirmProposed($listing, $this->admin);

        try {
            $this->cutover()->saveDecisions($listing, [$item->id => ['decision' => 'import']], $this->admin);
        } catch (ValidationException) {
            // refusing an import without a recorded quantity is acceptable
        }
        $this->cutover()->applyLegacy($listing, $this->admin);
        $this->assertNotSame(2, StayReservation::where('order_item_id', $item->id)->count(), 'The full quantity was imported for an unproven partial refund.');
    }

    public function test_1f_a_new_unknown_product_after_preparation_blocks_activation(): void
    {
        $listing = $this->prepareListing();
        $this->makeReady($listing, $this->admin);
        $this->reviewAll($listing, $this->admin);
        $this->cutover()->applyLegacy($listing, $this->admin);
        $this->assertSame([], $this->blocking($listing), 'precondition: ready');

        EventTicket::create(['event_id' => $this->ah['source']->id, 'name' => 'Glamping Dome', 'price' => 3000, 'status' => 'active', 'max_per_order' => 4]);
        $this->assertNotEmpty($this->blocking($listing));
    }

    public function test_1g_coverage_is_proven_by_unit_index_not_by_row_count(): void
    {
        $listing = $this->prepareListing();
        $this->makeReady($listing, $this->admin);
        $this->reviewAll($listing, $this->admin);
        $this->cutover()->applyLegacy($listing, $this->admin);
        $item = $this->ah['orders']['paid_hut']->items()->first();
        StayReservation::where('order_item_id', $item->id)->where('unit_index', 2)->update(['status' => StayReservation::RELEASED, 'stay_unit_id' => null]);

        $this->cutover()->applyLegacy($listing, $this->admin);
        $this->assertSame(2, StayReservation::where('order_item_id', $item->id)->whereIn('status', StayReservation::BLOCKING)->count(), 'A released row was counted as coverage.');
    }

    public function test_1h_existing_safeguard_a_new_sale_after_preparation_blocks_activation(): void
    {
        $listing = $this->prepareListing();
        $this->makeReady($listing, $this->admin);
        $this->reviewAll($listing, $this->admin);
        $this->cutover()->applyLegacy($listing, $this->admin);
        StayFixtures::order($this->ah['source'], 'paid', [[$this->ah['stay']['hut'], 1]]);

        $this->assertNotEmpty($this->blocking($listing));
    }

    public function test_1i_existing_safeguard_a_renamed_mapped_product_keeps_its_mapping_and_needs_reconfirmation(): void
    {
        $listing = $this->prepareListing();
        $this->makeReady($listing, $this->admin);
        $this->reviewAll($listing, $this->admin);
        $this->cutover()->applyLegacy($listing, $this->admin);
        $this->ah['stay']['hut']->update(['name' => 'Beach Hut']);

        $mapping = \App\Models\StaySourceMapping::where('source_event_ticket_id', $this->ah['stay']['hut']->id)->first();
        $this->assertSame('confirmed', $mapping->status);
        $this->assertTrue(collect($this->blocking($listing))->contains(fn ($b) => str_contains($b, 'changed')));
    }

    public function test_1j_existing_safeguard_an_order_paid_between_review_and_apply_is_confirmed(): void
    {
        $listing = $this->prepareListing();
        $this->makeReady($listing, $this->admin);
        $this->reviewAll($listing, $this->admin);
        $this->ah['orders']['pending_tent']->forceFill(['status' => 'paid', 'paid_at' => now()])->saveQuietly();

        $this->cutover()->applyLegacy($listing, $this->admin);
        $this->assertSame(StayReservation::CONFIRMED, StayReservation::where('order_id', $this->ah['orders']['pending_tent']->id)->value('status'));
    }

    /* ---------------------------------------------------------------- 2. one channel at a time */

    private function activeListing()
    {
        $listing = $this->prepareListing();
        $this->makeReady($listing, $this->admin);
        $this->reviewAll($listing, $this->admin);
        $this->cutover()->applyLegacy($listing, $this->admin);
        $this->cutover()->activate($listing, $this->admin);

        return $listing->fresh();
    }

    public function test_2a_resume_after_restoring_old_offers_is_refused(): void
    {
        $listing = $this->prepareListing();
        $this->makeReady($listing, $this->admin);
        $full = \App\Models\StayPeriod::where('event_id', $listing->id)->where('key', 'full-stay')->value('id');
        \App\Models\StaySourceMapping::where('event_id', $listing->id)->whereNotNull('stay_unit_type_id')->update(['stay_period_id' => $full]);
        $this->cutover()->confirmProposed($listing, $this->admin);
        $this->cutover()->markRemainingAsAdmission($listing, $this->admin);
        // No stay obligations at all in this variant (every earlier line declined with a reason), so restoring is allowed.
        $this->cutover()->saveDecisions($listing, $this->cutover()->legacyItems($listing)->mapWithKeys(fn ($r) => [$r['item']->id => ['decision' => 'skip', 'reason' => 'test: no stay owed']])->all(), $this->admin);
        $this->cutover()->activate($listing, $this->admin);
        $out = $this->cutover()->rollback($listing->fresh(), $this->admin, true);
        $this->assertNotEmpty($out['restored'], 'precondition: old offers restored');

        try {
            app(StaySetup::class)->resume($listing->fresh(), $this->admin);
        } catch (ValidationException) {
        }
        $this->assertFalse($listing->fresh()->staySalesOpen() && EventTicket::whereIn('id', collect($this->ah['stay'])->pluck('id'))->where('status', 'active')->exists(),
            'Both the old products and the new listing are on sale.');
    }

    public function test_2b_old_offers_are_not_restored_while_stays_are_committed(): void
    {
        $listing = $this->activeListing();
        $this->assertGreaterThan(0, StayReservation::whereIn('status', StayReservation::COMMITTED)->count());

        try {
            $this->cutover()->rollback($listing, $this->admin, true);
        } catch (ValidationException) {
        }
        $this->assertNotNull($listing->fresh()->stay_sales_paused_at, 'The pause must still happen.');
        foreach ($this->ah['stay'] as $t) {
            $this->assertSame('inactive', $t->fresh()->status, 'An old product without a stock limit was put back on sale over committed stays.');
        }
    }

    public function test_2c_the_event_editor_cannot_re_enable_a_retired_accommodation_product(): void
    {
        $this->activeListing();
        $source = $this->ah['source'];
        $rows = EventTicket::where('event_id', $source->id)->orderBy('id')->get()->map(fn ($t) => ['id' => $t->id, 'name' => $t->name, 'price' => $t->price, 'status' => 'active', 'max_per_order' => $t->max_per_order])->all();

        try {
            app(EventTicketSync::class)->sync($source, $rows);
        } catch (ValidationException) {
        }
        $this->assertSame('inactive', $this->ah['stay']['hut']->fresh()->status);
    }

    /* ---------------------------------------------------------------- 3. late payment as one booking */

    private function heldOrder(array $l, $period, array $types, int $minutes = 1)
    {
        $order = StayFixtures::order($l['event'], 'pending_payment', []);
        $lines = [];
        foreach ($types as $i => $type) {
            $item = $order->items()->create(['event_id' => $l['event']->id, 'ticket_name' => $type->name, 'ticket_price' => 1, 'quantity' => 1, 'line_total' => 1, 'item_type' => 'stay',
                'holder_name' => 'H', 'holder_email' => 'h@example.test', 'holder_phone' => '+201000000001']);
            $lines[] = ['type' => $type, 'item' => $item, 'unit_index' => 1, 'rate' => \App\Models\StayRate::where('stay_unit_type_id', $type->id)->where('stay_period_id', $period->id)->first()];
        }
        DB::transaction(fn () => app(StayInventory::class)->holdForOrder($order, $l['event'], $period, $lines, now()->addMinutes($minutes)));

        return $order;
    }

    public function test_3a_two_huts_after_expiry_with_one_left_confirm_nothing(): void
    {
        $l = StayFixtures::listing(['_huts' => 2]);
        $late = $this->heldOrder($l, $l['n1'], [$l['hut'], $l['hut']]);
        $this->travel(2)->minutes();
        $other = $this->heldOrder($l, $l['n1'], [$l['hut']], 60);

        app(StayInventory::class)->confirmForPaidOrder($late);
        $this->assertSame(0, StayReservation::where('order_id', $late->id)->where('status', StayReservation::CONFIRMED)->count(), 'Half a booking was confirmed.');
        $this->assertSame(1, app(StayInventory::class)->availability($l['event'], $l['n1'])[$l['hut']->id] ?? 0);
    }

    public function test_3b_mixed_hut_and_tent_with_the_tent_gone_confirm_nothing(): void
    {
        $l = StayFixtures::listing(['_huts' => 2, '_tents' => 1]);
        $late = $this->heldOrder($l, $l['n1'], [$l['hut'], $l['tent']]);
        $this->travel(2)->minutes();
        $this->heldOrder($l, $l['full'], [$l['tent']], 60);

        app(StayInventory::class)->confirmForPaidOrder($late);
        $this->assertSame(0, StayReservation::where('order_id', $late->id)->where('status', StayReservation::CONFIRMED)->count());
    }

    /* ---------------------------------------------------------------- 4. confirmed physical stock */

    public function test_4a_units_above_the_confirmed_stock_are_not_sellable(): void
    {
        $l = StayFixtures::listing(['_huts' => 10]);
        $l['hut']->update(['inventory_target' => 10]);
        app(StaySetup::class)->saveUnitTypes($l['event'], StayUnitType::where('event_id', $l['event']->id)->orderBy('sort_order')->get()
            ->map(fn ($t) => $t->only(['id', 'name', 'capacity_min', 'capacity_max', 'max_per_order', 'status']) + ['inventory_target' => $t->id === $l['hut']->id ? 6 : 1])->all(), $this->admin);

        $this->assertLessThanOrEqual(6, app(StayInventory::class)->availability($l['event'], $l['n1'])[$l['hut']->id] ?? 0);
        $this->assertNotEmpty($this->blocking($l['event']));
    }

    /* ---------------------------------------------------------------- 5. private voucher links */

    public function test_5a_the_voucher_qr_is_rendered_locally_without_leaking_the_token(): void
    {
        $l = StayFixtures::listing();
        $order = $this->heldOrder($l, $l['n1'], [$l['hut']], 60);
        $order->forceFill(['status' => 'paid', 'paid_at' => now()])->saveQuietly();
        app(StayInventory::class)->confirmForPaidOrder($order);
        $r = StayReservation::where('order_id', $order->id)->first();
        Http::fake();

        $voucher = app(StayVoucher::class);
        $this->assertFalse(method_exists($voucher, 'qrUrl') && str_contains($voucher->qrUrl($r), 'http') && ! str_starts_with($voucher->qrUrl($r), 'data:'), 'An external QR URL carries the token.');
        $pdf = $voucher->pdf($order);
        Http::assertNothingSent();
        $this->assertStringContainsString('/Subtype /Image', $pdf, 'The PDF voucher has no QR image.');
    }
}
