<?php

namespace Tests\Feature\Accommodation;

use App\Mail\StayVoucherMail;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PaymentAttempt;
use App\Models\PaymentRefund;
use App\Models\StayActivity;
use App\Models\StayPeriod;
use App\Models\StayReservation;
use App\Models\StaySourceMapping;
use App\Models\StayUnitType;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Accommodation\StayInventory;
use App\Services\Accommodation\StaySetup;
use Database\Seeders\AfterHoursAccommodationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Support\PreparesAfterHours;
use Tests\Support\StayFixtures;
use Tests\TestCase;

/** Issue 3 (final checks): earlier buyers keep exactly what was reviewed for them. FIXTURE data only. */
class BuyerAgreementTest extends TestCase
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
        $this->admin = $this->staffWith(['accommodation.view', 'accommodation.manage', 'accommodation.cutover', 'accommodation.operate'], 'ops@example.test');
    }

    private function period($listing, string $key): int
    {
        return (int) StayPeriod::where('event_id', $listing->id)->where('key', $key)->value('id');
    }

    private function typeId($listing, string $key): int
    {
        return (int) StayUnitType::where('event_id', $listing->id)->where('key', $key)->value('id');
    }

    private function mapping($listing, $ticket): StaySourceMapping
    {
        return StaySourceMapping::where('event_id', $listing->id)->where('source_event_ticket_id', $ticket->id)->firstOrFail();
    }

    private function row($listing, int $itemId): array
    {
        return $this->cutover()->legacyItems($listing)->first(fn ($r) => $r['item']->id === $itemId);
    }

    private function blocking($listing): array
    {
        return app(StaySetup::class)->readiness($listing->fresh())['blocking'];
    }

    private function item(string $order): OrderItem
    {
        return OrderItem::where('order_id', $this->ah['orders'][$order]->id)->orderBy('id')->firstOrFail();
    }

    private function pay(Order $order): void
    {
        $order->forceFill(['status' => 'paid', 'paid_at' => now()])->saveQuietly();
        app(StayInventory::class)->confirmForPaidOrder($order->fresh());
    }

    public function test_a_line_skipped_because_it_was_unpaid_needs_a_new_review_once_it_is_paid(): void
    {
        $listing = $this->prepareListing();
        $this->makeReady($listing, $this->admin);
        $this->reviewAll($listing, $this->admin);
        $tent = $this->item('pending_tent');
        $this->cutover()->saveDecisions($listing, [$tent->id => ['decision' => 'skip', 'reason' => 'Not paid, no stay owed']], $this->admin);
        $this->cutover()->applyLegacy($listing, $this->admin);
        $this->assertSame([], $this->blocking($listing));

        $this->ah['orders']['pending_tent']->forceFill(['status' => 'paid', 'paid_at' => now()])->saveQuietly();

        $this->assertTrue($this->row($listing, $tent->id)['stale'], 'payment changed the justification of the skip');
        $this->assertTrue(collect($this->blocking($listing))->contains(fn ($b) => str_contains($b, 'out of date') && str_contains($b, '#'.$tent->id)));
        try {
            $this->cutover()->activate($listing, $this->admin);
            $this->fail('Activation must wait for the new review.');
        } catch (\Illuminate\Validation\ValidationException) {
        }
        // The new review clears it.
        $this->cutover()->saveDecisions($listing, [$tent->id => ['decision' => 'import', 'stay_period_id' => $this->period($listing, 'full-stay')]], $this->admin);
        $this->cutover()->applyLegacy($listing, $this->admin);
        $this->assertSame([], $this->blocking($listing));
        $this->assertSame(StayReservation::CONFIRMED, StayReservation::where('order_item_id', $tent->id)->value('status'));
    }

    public function test_a_pending_import_that_becomes_paid_with_unchanged_terms_confirms_once_without_a_new_review(): void
    {
        $listing = $this->prepareListing();
        $this->makeReady($listing, $this->admin);
        $this->reviewAll($listing, $this->admin);
        $this->cutover()->applyLegacy($listing, $this->admin);
        $tent = $this->item('pending_tent');
        $this->assertSame(StayReservation::HELD, StayReservation::where('order_item_id', $tent->id)->value('status'));

        $this->pay($this->ah['orders']['pending_tent']);
        $this->pay($this->ah['orders']['pending_tent']); // duplicate callback

        $this->assertFalse($this->row($listing, $tent->id)['stale']);
        $this->assertSame(0, $this->cutover()->applyLegacy($listing, $this->admin)['applied']);
        $this->assertSame(1, StayReservation::where('order_item_id', $tent->id)->count());
        $this->assertSame(StayReservation::CONFIRMED, StayReservation::where('order_item_id', $tent->id)->value('status'));
        $this->assertSame([], $this->blocking($listing));
        Mail::assertNotSent(StayVoucherMail::class);
    }

    public function test_a_corrected_product_mapping_supersedes_the_reviewed_terms_and_is_never_applied_silently(): void
    {
        $exceptionOrder = StayFixtures::order($this->ah['source'], 'paid', [[$this->ah['stay']['tent'], 1]]);
        $listing = $this->prepareListing();
        $this->makeReady($listing, $this->admin);
        $n1 = $this->period($listing, 'night-1');
        $n2 = $this->period($listing, 'night-2');
        $full = $this->period($listing, 'full-stay');
        $tentMap = $this->mapping($listing, $this->ah['stay']['tent']);
        // Reviewed: the Tent product granted Night 1.
        StaySourceMapping::where('event_id', $listing->id)->whereNotNull('stay_unit_type_id')->update(['stay_period_id' => $full]);
        $tentMap->update(['stay_period_id' => $n1]);
        $this->cutover()->confirmProposed($listing, $this->admin);
        $this->cutover()->markRemainingAsAdmission($listing, $this->admin);
        $this->cutover()->acceptProposals($listing, $this->admin);
        $pending = $this->item('pending_tent');
        $exception = OrderItem::where('order_id', $exceptionOrder->id)->firstOrFail();
        $this->assertSame($n1, (int) $this->row($listing, $pending->id)['decision']->stay_period_id);
        // A documented per-order exception: this buyer was sold Night 2 (written confirmation).
        $this->cutover()->saveDecisions($listing, [$exception->id => ['decision' => 'import', 'stay_period_id' => $n2, 'reason' => 'Organiser e-mail confirms Night 2 for this buyer']], $this->admin);

        // Before apply, the organiser corrects the product: it granted the Full stay, not Night 1.
        $this->cutover()->saveMappings($listing, [$tentMap->id => ['status' => 'confirmed', 'stay_unit_type_id' => $tentMap->stay_unit_type_id, 'stay_period_id' => $full]], $this->admin);

        $this->assertTrue($this->row($listing, $pending->id)['stale'], 'the decision that followed the product is superseded');
        $this->assertFalse($this->row($listing, $exception->id)['stale'], 'a documented per-order exception is kept');
        $out = $this->cutover()->applyLegacy($listing, $this->admin);
        $this->assertSame(0, StayReservation::where('order_item_id', $pending->id)->count(), 'superseded Night 1 terms were applied');
        $this->assertTrue(collect($out['conflicts'])->contains(fn ($c) => str_contains($c, '#'.$pending->id) && str_contains($c, 'changed since it was reviewed')));
        $this->assertSame($n2, (int) StayReservation::where('order_item_id', $exception->id)->value('stay_period_id'));
        $this->assertTrue(collect($this->blocking($listing))->contains(fn ($b) => str_contains($b, 'out of date')));

        // Corrected product type (Tent → Hut) also supersedes the exception's type.
        $this->cutover()->saveMappings($listing, [$tentMap->id => ['status' => 'confirmed', 'stay_unit_type_id' => $this->typeId($listing, 'hut'), 'stay_period_id' => $full]], $this->admin);
        $this->assertTrue($this->row($listing, $pending->id)['stale']);

        // Re-reviewed under the corrected terms: applied as Hut / Full stay.
        $this->cutover()->saveDecisions($listing, [$pending->id => ['decision' => 'import']], $this->admin);
        $this->cutover()->applyLegacy($listing, $this->admin);
        $r = StayReservation::where('order_item_id', $pending->id)->firstOrFail();
        $this->assertSame([$this->typeId($listing, 'hut'), $full], [(int) $r->stay_unit_type_id, (int) $r->stay_period_id]);
    }

    public function test_reservations_are_checked_against_the_reviewed_terms_not_only_counted(): void
    {
        $listing = $this->prepareListing();
        $this->makeReady($listing, $this->admin);
        $this->reviewAll($listing, $this->admin); // Tent: Full stay
        $this->cutover()->applyLegacy($listing, $this->admin);
        $pending = $this->item('pending_tent');
        $before = StayReservation::where('order_item_id', $pending->id)->firstOrFail();

        // The reviewer changes this buyer's stay to Night 1 (documented exception).
        $this->cutover()->saveDecisions($listing, [$pending->id => ['decision' => 'import', 'stay_period_id' => $this->period($listing, 'night-1'), 'reason' => 'Buyer bought Night 1 only (receipt R-7)']], $this->admin);
        $row = $this->row($listing, $pending->id);
        $this->assertSame(0, $row['applied'], 'a Full stay reservation does not satisfy a Night 1 decision');
        $this->assertSame([1], $row['wrong_terms']);
        $this->assertTrue(collect($this->blocking($listing))->contains(fn ($b) => str_contains($b, 'different terms')));

        $out = $this->cutover()->applyLegacy($listing, $this->admin);
        $this->assertTrue(collect($out['conflicts'])->contains(fn ($c) => str_contains($c, '#'.$pending->id) && str_contains($c, 'different terms')));
        $this->assertSame(1, StayReservation::where('order_item_id', $pending->id)->count(), 'no duplicate was created next to the old reservation');

        // Staff cancel the old reservation from the dashboard; apply then creates the reviewed one.
        $this->actingAs($this->admin)->post(route('admin.accommodation.reservations.transition', $before), ['action' => 'cancel', 'note' => 'Wrong stay'])->assertSessionHasNoErrors();
        $this->cutover()->applyLegacy($listing, $this->admin);
        $live = StayReservation::where('order_item_id', $pending->id)->where('status', StayReservation::HELD)->firstOrFail();
        $this->assertSame($this->period($listing, 'night-1'), (int) $live->stay_period_id);
        $this->assertSame([], $this->row($listing, $pending->id)['wrong_terms']);
    }

    public function test_one_identified_unit_refunded_after_apply_is_reconciled_from_the_dashboard(): void
    {
        $listing = $this->prepareListing();
        $this->makeReady($listing, $this->admin);
        $this->reviewAll($listing, $this->admin);
        $this->cutover()->applyLegacy($listing, $this->admin);
        $hut = $this->item('paid_hut');
        $this->assertSame(2, StayReservation::where('order_item_id', $hut->id)->whereIn('status', StayReservation::COMMITTED)->count());

        // One identified unit is refunded (its ticket is refund-cancelled) before activation.
        Ticket::where('order_item_id', $hut->id)->orderBy('id')->skip(1)->first()->forceFill(['status' => 'canceled', 'cancellation_source' => Ticket::SOURCE_REFUND])->saveQuietly();
        $this->ah['orders']['paid_hut']->forceFill(['status' => 'partially_refunded'])->saveQuietly();
        $history = fn () => [Order::orderBy('id')->get()->toArray(), Ticket::orderBy('id')->get()->toArray(), PaymentAttempt::orderBy('id')->get()->toArray(), PaymentRefund::orderBy('id')->get()->toArray()];
        $snapshot = $history();

        $row = $this->row($listing, $hut->id);
        $this->assertTrue($row['stale']);
        $this->assertSame(1, $row['entitled']);
        $this->assertSame([2], $row['excess']);

        // The decision stays editable on the screen for an applied line (only its stay and type are locked).
        $html = $this->actingAs($this->admin)->get(route('admin.accommodation.review', $listing))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<input[^>]*name="decisions\['.$hut->id.'\]\[quantity\]"(?![^>]*disabled)[^>]*>/', $html);

        $this->actingAs($this->admin)->post(route('admin.accommodation.review.action', $listing), ['action' => 'decisions', 'decisions' => [$hut->id => [
            'decision' => 'import', 'stay_period_id' => $this->period($listing, 'full-stay'), 'quantity' => 1, 'reason' => 'Unit 2 refunded with ticket (refund R-9)']]])
            ->assertSessionHasNoErrors();
        $this->assertFalse($this->row($listing, $hut->id)['stale']);
        $this->assertTrue(collect($this->blocking($listing))->contains(fn ($b) => str_contains($b, 'more stays than their verified quantity')));

        $extra = StayReservation::where('order_item_id', $hut->id)->where('unit_index', 2)->firstOrFail();
        $this->actingAs($this->admin)->post(route('admin.accommodation.reservations.transition', $extra), ['action' => 'cancel', 'note' => 'Refunded unit'])->assertSessionHasNoErrors();

        $row = $this->row($listing, $hut->id);
        $this->assertSame([false, [], 1, 1], [$row['stale'], $row['excess'], $row['applied'], $row['target']]);
        $this->assertSame(StayReservation::CONFIRMED, StayReservation::where('order_item_id', $hut->id)->where('unit_index', 1)->value('status'), 'the remaining commitment is kept');
        $this->assertSame([], $this->blocking($listing));
        $this->assertSame($snapshot, $history(), 'orders, tickets and payments are never rewritten');
        $this->assertSame(2, StayActivity::where('action', 'legacy_decision')->where('properties->order_item_id', $hut->id)->count());
    }

    public function test_the_twelve_fixture_units_reconcile_as_five_admission_six_stays_one_refunded_and_repeat_identically(): void
    {
        $listing = $this->prepareListing();
        $this->makeReady($listing, $this->admin);
        $this->reviewAll($listing, $this->admin);
        $runs = [];
        for ($i = 0; $i < 2; $i++) {
            (new AfterHoursAccommodationSeeder)->run();
            $this->cutover()->applyLegacy($listing, $this->admin);
            $t = $this->cutover()->auditTotals($listing);
            $runs[] = [$t, StayReservation::orderBy('id')->get(['id', 'order_item_id', 'unit_index', 'status', 'stay_unit_id', 'stay_period_id'])->toArray()];
        }
        [$t] = $runs[0];
        $this->assertSame(12, $t['units']);
        $this->assertSame(5, $t['admission']['units']);
        $this->assertSame(6, $t['import_units']);
        $this->assertSame(6, $t['applied_units']);
        $this->assertSame(1, $t['closed_units']);
        $this->assertSame(0, $t['undecided_units']);
        $this->assertSame($t['units'], $t['admission']['units'] + $t['import_units'] + $t['closed_units'] + $t['declined_units'] + $t['undecided_units']);
        $this->assertSame($runs[0], $runs[1], 'a second preparation + apply changed the result');
        fwrite(STDOUT, "\n  12-unit reconciliation: admission {$t['admission']['units']}, imported {$t['import_units']}, refunded/closed {$t['closed_units']}, declined {$t['declined_units']}\n");
    }
}
