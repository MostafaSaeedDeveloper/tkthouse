<?php

namespace Tests\Feature\Accommodation;

use App\Mail\StayVoucherMail;
use App\Models\EventTicket;
use App\Models\StayRate;
use App\Models\StayReservation;
use App\Models\StayUnit;
use App\Models\User;
use App\Services\Accommodation\StayInventory;
use App\Services\Accommodation\StayOperations;
use App\Services\Accommodation\StaySelection;
use App\Services\Accommodation\StaySetup;
use App\Services\Accommodation\StayVoucher;
use App\Services\Events\EventTicketSync;
use App\Services\Notifications\AdminNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\Support\PreparesAfterHours;
use Tests\Support\StayFixtures;
use Tests\TestCase;

/** Issues 2–5: one sales channel at a time, late payment as one booking, confirmed stock, private voucher QR. FIXTURE data. */
class ChannelAndSettlementTest extends TestCase
{
    use PreparesAfterHours, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::preventStrayRequests();
        $this->admin = $this->staffWith(['accommodation.view', 'accommodation.manage', 'accommodation.cutover', 'accommodation.operate'], 'ops@example.test');
    }

    private function enc(int $period, array $units): string
    {
        return rtrim(strtr(base64_encode(json_encode(['period' => $period, 'units' => $units])), '+/', '-_'), '=');
    }

    private function cart(array $rows): string
    {
        return rtrim(strtr(base64_encode(json_encode($rows)), '+/', '-_'), '=');
    }

    /** Both channels must never be able to sell: the listing open AND a mapped old product sellable. */
    private function assertOneChannel($listing, array $stay): void
    {
        $listing = $listing->fresh();
        $legacyOpen = $this->cutover()->lockAndListSellableLegacyOffers($listing, lock: false) !== [];
        $this->assertFalse($listing->staySalesOpen() && $legacyOpen, 'Old products and the accommodation page are both on sale.');
        if ($listing->staySalesOpen()) {
            foreach ($stay as $t) {
                $this->get(route('front.checkout', ['event' => $t->event_id, 'cart' => $this->cart([['ticket_id' => $t->id, 'qty' => 1]])]))->assertSessionHas('error');
            }
        }
    }

    private function heldOrder(array $l, $period, array $types, int $minutes = 1)
    {
        $order = StayFixtures::order($l['event'], 'pending_payment', []);
        $lines = [];
        foreach ($types as $type) {
            $item = $order->items()->create(['event_id' => $l['event']->id, 'ticket_name' => $type->name, 'ticket_price' => 1, 'quantity' => 1, 'line_total' => 1, 'item_type' => 'stay',
                'holder_name' => 'H', 'holder_email' => 'h@example.test', 'holder_phone' => '+201000000001']);
            $lines[] = ['type' => $type, 'item' => $item, 'unit_index' => 1, 'rate' => StayRate::where('stay_unit_type_id', $type->id)->where('stay_period_id', $period->id)->first()];
        }
        DB::transaction(fn () => app(StayInventory::class)->holdForOrder($order, $l['event'], $period, $lines, now()->addMinutes($minutes)));

        return $order;
    }

    /* ======================================================================== 2. one channel at a time */

    public function test_normal_pause_and_resume_while_old_offers_stay_retired(): void
    {
        $ah = StayFixtures::afterHours();
        $listing = $this->prepareListing();
        $this->makeReady($listing, $this->admin);
        $this->reviewAll($listing, $this->admin);
        $this->cutover()->applyLegacy($listing, $this->admin);
        $this->cutover()->activate($listing, $this->admin);
        $manager = $this->staffWith(['accommodation.view', 'accommodation.manage']);

        $this->actingAs($manager)->post(route('admin.accommodation.sales', $listing), ['action' => 'pause'])->assertSessionHas('success');
        $this->assertFalse($listing->fresh()->staySalesOpen());
        $this->actingAs($manager)->post(route('admin.accommodation.sales', $listing), ['action' => 'resume'])->assertSessionHas('success');
        $this->assertTrue($listing->fresh()->staySalesOpen());
        $this->assertOneChannel($listing, $ah['stay']);
    }

    public function test_rollback_with_confirmed_stays_pauses_but_keeps_old_offers_closed(): void
    {
        $ah = StayFixtures::afterHours();
        $listing = $this->prepareListing();
        $this->makeReady($listing, $this->admin);
        $this->reviewAll($listing, $this->admin);
        $this->cutover()->applyLegacy($listing, $this->admin);
        $this->cutover()->activate($listing, $this->admin);

        $this->actingAs($this->admin)->post(route('admin.accommodation.review.action', $listing), ['action' => 'rollback', 'reopen_legacy' => 1])
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'NOT reopened'));
        $this->assertNotNull($listing->fresh()->stay_sales_paused_at);
        foreach ($ah['stay'] as $t) {
            $this->assertSame('inactive', $t->fresh()->status);
        }
        $this->assertSame(6, StayReservation::whereIn('status', StayReservation::BLOCKING)->count()); // nothing deleted
        // A normal resume is still possible (old offers never came back).
        app(StaySetup::class)->resume($listing->fresh(), $this->admin);
        $this->assertOneChannel($listing, $ah['stay']);
    }

    public function test_rollback_without_stays_restores_then_only_a_fresh_authorised_cutover_reopens(): void
    {
        $ah = StayFixtures::afterHours();
        $listing = $this->prepareListing();
        $this->makeReady($listing, $this->admin);
        $full = \App\Models\StayPeriod::where('event_id', $listing->id)->where('key', 'full-stay')->value('id');
        \App\Models\StaySourceMapping::where('event_id', $listing->id)->whereNotNull('stay_unit_type_id')->update(['stay_period_id' => $full]);
        $this->cutover()->confirmProposed($listing, $this->admin);
        $this->cutover()->markRemainingAsAdmission($listing, $this->admin);
        $this->cutover()->saveDecisions($listing, $this->cutover()->legacyItems($listing)->mapWithKeys(fn ($r) => [$r['item']->id => ['decision' => 'skip', 'reason' => 'test: no stay owed']])->all(), $this->admin);
        $this->cutover()->activate($listing, $this->admin);

        $out = $this->cutover()->rollback($listing->fresh(), $this->admin, true);
        $this->assertCount(3, $out['restored']);
        $this->assertSame('active', $ah['stay']['hut']->fresh()->status);

        // Direct requests: a manager's resume is refused; a manager cannot activate; the setup page shows the cutover route.
        $manager = $this->staffWith(['accommodation.view', 'accommodation.manage']);
        $this->actingAs($manager)->post(route('admin.accommodation.sales', $listing), ['action' => 'resume'])->assertSessionHasErrors('event');
        $this->actingAs($manager)->post(route('admin.accommodation.review.action', $listing), ['action' => 'activate', 'confirm' => 1])->assertForbidden();
        $this->actingAs($manager)->get(route('admin.accommodation.setup', $listing))->assertOk()->assertSee('only reopen through a fresh activation')->assertDontSee('Resume sales');
        $this->assertOneChannel($listing, $ah['stay']);

        // The authorised cutover re-runs every check and retires the old offers atomically again.
        $this->actingAs($this->admin)->post(route('admin.accommodation.review.action', $listing), ['action' => 'activate', 'confirm' => 1])->assertSessionHas('success');
        $this->assertTrue($listing->fresh()->staySalesOpen());
        $this->assertSame('inactive', $ah['stay']['hut']->fresh()->status);
        $this->assertOneChannel($listing, $ah['stay']);
    }

    public function test_an_order_awaiting_payment_keeps_the_old_offers_closed_and_its_late_payment_confirms(): void
    {
        $ah = StayFixtures::afterHours();
        $listing = $this->prepareListing();
        $this->makeReady($listing, $this->admin);
        $this->reviewAll($listing, $this->admin);
        $this->cutover()->applyLegacy($listing, $this->admin);
        $this->cutover()->activate($listing, $this->admin);
        // Only the pending legacy tent remains: drop the committed ones to isolate "awaiting payment".
        StayReservation::where('order_id', '!=', $ah['orders']['pending_tent']->id)->update(['status' => StayReservation::CANCELLED]);

        $out = $this->cutover()->rollback($listing->fresh(), $this->admin, true);
        $this->assertSame([], $out['restored']);
        $this->assertStringContainsString('still being paid for', $out['restore_refused']);

        $ah['orders']['pending_tent']->forceFill(['status' => 'paid', 'paid_at' => now()])->saveQuietly();
        app(StayInventory::class)->confirmForPaidOrder($ah['orders']['pending_tent']->fresh());
        $this->assertSame(StayReservation::CONFIRMED, StayReservation::where('order_id', $ah['orders']['pending_tent']->id)->value('status'));
        Mail::assertNotSent(StayVoucherMail::class); // imported historical line: no new customer message
    }

    public function test_the_editor_guard_covers_only_retired_accommodation_products_and_stale_carts_are_refused(): void
    {
        $ah = StayFixtures::afterHours();
        $listing = $this->prepareListing();
        $this->makeReady($listing, $this->admin);
        $this->reviewAll($listing, $this->admin);
        $this->cutover()->applyLegacy($listing, $this->admin);
        $staleCart = $this->cart([['ticket_id' => $ah['stay']['tent']->id, 'qty' => 1]]);
        $this->cutover()->activate($listing, $this->admin);

        $source = $ah['source'];
        $row = fn ($t, $status) => ['id' => $t->id, 'name' => $t->name, 'price' => $t->price, 'status' => $status, 'max_per_order' => $t->max_per_order];
        $all = fn (array $overrides) => EventTicket::where('event_id', $source->id)->orderBy('id')->get()->map(fn ($t) => $row($t, $overrides[$t->id] ?? $t->status))->all();

        // An unrelated admission product can be switched off and on as before.
        app(EventTicketSync::class)->sync($source, $all([$ah['ordinary'][2]->id => 'inactive']));
        $this->assertSame('inactive', $ah['ordinary'][2]->fresh()->status);
        app(EventTicketSync::class)->sync($source, $all([$ah['ordinary'][2]->id => 'active']));
        $this->assertSame('active', $ah['ordinary'][2]->fresh()->status);

        // A retired accommodation product cannot be put back on sale from the editor.
        try {
            app(EventTicketSync::class)->sync($source, $all([$ah['stay']['tent']->id => 'active']));
            $this->fail('Re-enabling a retired accommodation product must be refused.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('accommodation page', collect($e->errors())->flatten()->first());
        }
        // Even if the row were re-enabled behind the editor's back, checkout keeps refusing it (stale cart / old page).
        EventTicket::whereKey($ah['stay']['tent']->id)->update(['status' => 'active']);
        $this->get(route('front.checkout', ['event' => $source->id, 'cart' => $staleCart]))->assertRedirect()->assertSessionHas('error');
    }

    /* ======================================================================== 3. late payment as one booking */

    public function test_a_late_booking_goes_to_review_once_and_the_voucher_is_sent_once_after_staff_recovery(): void
    {
        $notifier = $this->spy(AdminNotifier::class);
        $l = StayFixtures::listing(['_huts' => 2]);
        $late = $this->heldOrder($l, $l['n1'], [$l['hut'], $l['hut']]);
        $this->travel(2)->minutes();
        $blocker = $this->heldOrder($l, $l['n1'], [$l['hut']], 30);
        $late->forceFill(['status' => 'paid', 'paid_at' => now()])->saveQuietly();

        $issuance = app(\App\Services\TicketIssuanceService::class);
        $issuance->issueIfPaid($late->fresh());
        $issuance->issueIfPaid($late->fresh()); // duplicate callback
        app(StayInventory::class)->confirmForPaidOrder($late->fresh()); // delayed worker

        $this->assertSame(2, StayReservation::where('order_id', $late->id)->where('status', StayReservation::CONFLICT)->count());
        $this->assertSame(0, StayReservation::where('order_id', $late->id)->whereNotNull('stay_unit_id')->count());
        $notifier->shouldHaveReceived('stayConflict')->once();
        Mail::assertNotSent(StayVoucherMail::class);
        $this->assertSame(0, \App\Models\IssuedTicket::where('order_id', $late->id)->count());
        $this->assertSame('paid', $late->fresh()->status); // payment preserved, nothing refunded

        // The other customer's hold lapses; staff assign both units. The voucher goes out once, after the last one.
        $this->travel(31)->minutes();
        app(StayInventory::class)->expireLapsedHolds();
        $units = StayUnit::where('stay_unit_type_id', $l['hut']->id)->orderBy('id')->pluck('id');
        $rows = StayReservation::where('order_id', $late->id)->orderBy('id')->get();
        app(StayOperations::class)->assignUnit($rows[0], $units[0], $this->admin);
        Mail::assertNotSent(StayVoucherMail::class);
        app(StayOperations::class)->assignUnit($rows[1], $units[1], $this->admin);
        Mail::assertSent(StayVoucherMail::class, 1);
        app(StayOperations::class)->assignUnit($rows[1]->fresh(), $units[1], $this->admin); // re-save: nothing more
        $issuance->issueIfPaid($late->fresh());
        Mail::assertSent(StayVoucherMail::class, 1);
    }

    public function test_a_failed_transaction_confirms_nothing_and_a_retry_succeeds(): void
    {
        $l = StayFixtures::listing(['_huts' => 2]);
        $order = $this->heldOrder($l, $l['n1'], [$l['hut'], $l['hut']]);
        $this->travel(2)->minutes();
        $calls = 0;
        StayReservation::saving(function ($r) use (&$calls) {
            if ($r->status === StayReservation::CONFIRMED && ++$calls === 2) {
                throw new \RuntimeException('simulated database failure');
            }
        });
        try {
            app(StayInventory::class)->confirmForPaidOrder($order);
            $this->fail('expected the simulated failure');
        } catch (\RuntimeException) {
        }
        $this->assertSame(0, StayReservation::where('order_id', $order->id)->where('status', StayReservation::CONFIRMED)->count());

        $this->assertSame(2, array_sum(app(StayInventory::class)->confirmForPaidOrder($order)));
        $this->assertSame(2, StayReservation::where('order_id', $order->id)->where('status', StayReservation::CONFIRMED)->distinct()->count('stay_unit_id'));
    }

    public function test_a_late_full_stay_keeps_one_unit_for_the_whole_stay_and_never_reuses_a_unit(): void
    {
        $l = StayFixtures::listing(['_huts' => 2]);
        $late = $this->heldOrder($l, $l['full'], [$l['hut'], $l['hut']]);
        $this->travel(2)->minutes();
        // Night 1 on HUT-01 and Night 2 on HUT-02 are sold meanwhile: no unit is free for the whole stay.
        $a = $this->heldOrder($l, $l['n1'], [$l['hut']], 60);
        $b = $this->heldOrder($l, $l['n2'], [$l['hut']], 60);
        $this->assertNotSame(StayReservation::where('order_id', $a->id)->value('stay_unit_id'), null);

        app(StayInventory::class)->confirmForPaidOrder($late);
        $this->assertSame(0, StayReservation::where('order_id', $late->id)->where('status', StayReservation::CONFIRMED)->count());
    }

    public function test_a_mixed_historical_order_keeps_its_legacy_line_handling(): void
    {
        $ah = StayFixtures::afterHours();
        $listing = $this->prepareListing();
        $this->makeReady($listing, $this->admin, units: 1);
        $this->reviewAll($listing, $this->admin);
        $out = $this->cutover()->applyLegacy($listing, $this->admin);

        // One hut exists. The 2-hut line cannot be fully allocated, so it takes NOTHING (no half line) and is reported;
        // the separate 1-hut line still gets its unit, and the mixed order's admission line is never touched.
        $paidHut = $ah['orders']['paid_hut']->items()->first();
        $partialHut = $ah['orders']['partial_hut']->items()->first();
        $this->assertSame(0, StayReservation::where('order_item_id', $paidHut->id)->count());
        $this->assertTrue(collect($out['conflicts'])->contains(fn ($c) => str_contains($c, '#'.$paidHut->id)));
        $this->assertSame(1, StayReservation::where('order_item_id', $partialHut->id)->count());
        $mixedLines = $ah['orders']['mixed']->items()->get();
        $this->assertSame(1, StayReservation::whereIn('order_item_id', $mixedLines->pluck('id'))->count());
        $this->assertTrue(collect(app(StaySetup::class)->readiness($listing->fresh())['blocking'])->contains(fn ($b) => str_contains($b, 'do not hold all their units')));
        Mail::assertNotSent(StayVoucherMail::class);
    }

    /* ======================================================================== 4. confirmed physical stock */

    public function test_confirmed_stock_caps_sales_before_and_after_activation_and_nights_share_units(): void
    {
        $l = StayFixtures::listing(['_huts' => 10]);
        $l['hut']->update(['inventory_target' => 10, 'max_per_order' => 10]);
        $l['tent']->update(['inventory_target' => 1]);
        $inv = app(StayInventory::class);
        $this->assertSame(10, $inv->availability($l['event'], $l['n1'])[$l['hut']->id]);

        // Live listing: the organiser confirms only 6 real huts.
        $l['hut']->update(['inventory_target' => 6]);
        $this->assertSame(6, $inv->availability($l['event'], $l['n1'])[$l['hut']->id]);
        $ready = app(StaySetup::class)->readiness($l['event']->fresh());
        $this->assertTrue(collect($ready['blocking'])->contains(fn ($b) => str_contains($b, '10 active units but the confirmed stock is 6') && str_contains($b, 'Deactivate 4 unit(s)')));
        try {
            app(StaySelection::class)->build($l['event']->fresh(), $l['n1']->id, [$l['hut']->id => 1]);
            $this->fail('Checkout must be refused until the stock is reconciled.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('temporarily unavailable', collect($e->errors())->flatten()->first());
        }
        $l['event']->forceFill(['stay_sales_paused_at' => now()])->save();
        try {
            app(StaySetup::class)->resume($l['event']->fresh(), $this->admin);
            $this->fail('Resume must be refused until the stock is reconciled.');
        } catch (ValidationException) {
        }

        // Reconcile with existing bookings: occupied units are never removed, free ones are deactivated.
        $l['event']->forceFill(['stay_sales_paused_at' => null])->save();
        $l['hut']->update(['inventory_target' => 10]);
        $this->heldOrder($l, $l['n1'], [$l['hut'], $l['hut']], 60);
        $busy = StayReservation::pluck('stay_unit_id')->all();
        $res = app(StaySetup::class)->generateUnits($l['hut']->fresh(), 6, $this->admin);
        $this->assertSame(4, $res['deactivated']);
        $this->assertSame(2, StayUnit::whereIn('id', $busy)->where('is_active', true)->count());
        $this->assertSame([], collect(app(StaySetup::class)->readiness($l['event']->fresh())['blocking'])->filter(fn ($b) => str_contains($b, 'Hut'))->values()->all());
        // Night 1 has 2 of 6 taken; Night 2 still has 6; the Full stay needs a unit free on both nights.
        $this->assertSame(4, $inv->availability($l['event'], $l['n1'])[$l['hut']->id]);
        $this->assertSame(6, $inv->availability($l['event'], $l['n2'])[$l['hut']->id]);
        $this->assertSame(4, $inv->availability($l['event'], $l['full'])[$l['hut']->id]);
    }

    public function test_fewer_units_than_the_target_never_create_supply_and_the_order_limit_is_not_stock(): void
    {
        $l = StayFixtures::listing(['_huts' => 3]);
        $l['hut']->update(['inventory_target' => 8, 'max_per_order' => 10]);
        $this->assertSame(3, app(StayInventory::class)->availability($l['event'], $l['full'])[$l['hut']->id]);
        $this->assertTrue(collect(app(StaySetup::class)->readiness($l['event']->fresh())['warnings'])->contains(fn ($w) => str_contains($w, 'only 3 can be sold')));
        try {
            app(StaySelection::class)->build($l['event']->fresh(), $l['full']->id, [$l['hut']->id => 4]);
            $this->fail('Only 3 huts exist.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Only 3 Hut left', collect($e->errors())->flatten()->first());
        }
    }

    public function test_staff_cannot_assign_a_unit_beyond_the_confirmed_stock(): void
    {
        $l = StayFixtures::listing(['_huts' => 3]);
        $l['hut']->update(['inventory_target' => 3]);
        $order = $this->heldOrder($l, $l['n1'], [$l['hut'], $l['hut']], 60);
        StayReservation::where('order_id', $order->id)->update(['status' => StayReservation::CONFIRMED]);
        $conflict = StayReservation::create(['event_id' => $l['event']->id, 'order_id' => $order->id, 'order_item_id' => StayReservation::where('order_id', $order->id)->value('order_item_id'), 'unit_index' => 9,
            'stay_unit_type_id' => $l['hut']->id, 'stay_period_id' => $l['n1']->id, 'status' => StayReservation::CONFLICT, 'starts_at' => $l['n1']->starts_at, 'ends_at' => $l['n1']->ends_at,
            'price' => 1, 'currency' => 'EGP', 'booking_reference' => StayReservation::newReference(), 'voucher_token' => StayReservation::newVoucherToken(), 'source' => StayReservation::SOURCE_CHECKOUT]);
        $order->forceFill(['status' => 'paid'])->saveQuietly();
        $l['hut']->update(['inventory_target' => 2]); // confirmed stock lowered: both remaining slots are already committed
        $free = StayUnit::where('stay_unit_type_id', $l['hut']->id)->whereNotIn('id', StayReservation::whereNotNull('stay_unit_id')->pluck('stay_unit_id'))->value('id');

        $this->expectException(ValidationException::class);
        app(StayOperations::class)->assignUnit($conflict, $free, $this->admin);
    }

    /* ======================================================================== 5. private voucher links */

    public function test_voucher_pdf_and_email_render_with_network_disabled_and_no_external_token(): void
    {
        $l = StayFixtures::listing();
        $order = $this->heldOrder($l, $l['n1'], [$l['hut']], 60);
        $order->forceFill(['status' => 'paid', 'paid_at' => now()])->saveQuietly();
        app(StayInventory::class)->confirmForPaidOrder($order);
        $r = StayReservation::where('order_id', $order->id)->first();
        Http::fake();

        $voucher = app(StayVoucher::class);
        $this->assertFalse(method_exists($voucher, 'qrUrl'));
        $img = $voucher->qrImage($voucher->qrTarget($r));
        $this->assertStringStartsWith('data:image/', $img);

        $html = view('emails.stays.voucher-pdf', ['order' => $order->fresh('customer'), 'rows' => $voucher->reservations($order), 'qr' => [$r->id => $img]])->render();
        $this->assertDoesNotMatchRegularExpression('#https?://[^"\']*'.preg_quote($r->voucher_token, '#').'#', $html);
        $this->assertStringNotContainsString('qrserver', $html);
        $this->assertStringContainsString($r->booking_reference, $html);

        $mail = (new StayVoucherMail($order->fresh()));
        $mailHtml = $mail->render();
        $this->assertStringNotContainsString($r->voucher_token, $mailHtml);
        $this->assertStringContainsString('/Subtype /Image', $voucher->pdf($order));
        Http::assertNothingSent();

        // The QR decodes to the authorised read-only staff URL.
        if (extension_loaded('gd')) {
            $decoded = (new \chillerlan\QRCode\QRCode)->readFromBlob(base64_decode(substr($img, strpos($img, ',') + 1)));
            $this->assertSame($voucher->qrTarget($r), (string) $decoded);
        }
    }

    public function test_the_voucher_destination_denies_unauthorised_access(): void
    {
        $l = StayFixtures::listing();
        $order = $this->heldOrder($l, $l['n1'], [$l['hut']], 60);
        $r = StayReservation::where('order_id', $order->id)->first();
        $url = app(StayVoucher::class)->qrTarget($r);

        $this->get($url)->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
        $other = StayFixtures::listing();
        $scoped = $this->staffWith(['accommodation.view']);
        DB::table('user_managed_events')->insert(['user_id' => $scoped->id, 'event_id' => $other['event']->id]);
        $this->actingAs($scoped)->get($url)->assertNotFound();
        $this->actingAs($this->admin)->get($url)->assertRedirect(route('admin.accommodation.reservations.show', $r));
        $this->assertSame(StayReservation::HELD, $r->fresh()->status);
    }
}
