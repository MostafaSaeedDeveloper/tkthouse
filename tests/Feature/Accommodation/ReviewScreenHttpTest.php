<?php

namespace Tests\Feature\Accommodation;

use App\Models\OrderItem;
use App\Models\StayActivity;
use App\Models\StayLegacyDecision;
use App\Models\StayPeriod;
use App\Models\StayReservation;
use App\Models\StaySourceMapping;
use App\Models\StayUnitType;
use App\Models\User;
use App\Services\Accommodation\StaySetup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Support\PreparesAfterHours;
use Tests\Support\StayFixtures;
use Tests\TestCase;

/**
 * Issue 2 (final checks): the review screen, exercised through its real entry point (authenticated HTTP posts to the
 * review action), not by calling the service. FIXTURE data only.
 */
class ReviewScreenHttpTest extends TestCase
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

    private function review(User $user, $listing, array $data)
    {
        return $this->actingAs($user)->post(route('admin.accommodation.review.action', $listing), $data);
    }

    private function full($listing): int
    {
        return (int) StayPeriod::where('event_id', $listing->id)->where('key', 'full-stay')->value('id');
    }

    private function typeId($listing, string $key): int
    {
        return (int) StayUnitType::where('event_id', $listing->id)->where('key', $key)->value('id');
    }

    private function mapping($listing, $ticket): StaySourceMapping
    {
        return StaySourceMapping::where('event_id', $listing->id)->where('source_event_ticket_id', $ticket->id)->firstOrFail();
    }

    private function blocking($listing): array
    {
        return app(StaySetup::class)->readiness($listing->fresh())['blocking'];
    }

    public function test_classify_the_rest_as_admission_is_accepted_validated_and_audited(): void
    {
        $listing = $this->prepareListing();

        $this->review($this->admin, $listing, ['action' => 'admission_rest'])
            ->assertSessionHasNoErrors()->assertRedirect(route('admin.accommodation.review', $listing))->assertSessionHas('success');

        foreach ($this->ah['ordinary'] as $t) {
            $this->assertSame('rejected', $this->mapping($listing, $t)->status);
        }
        foreach ($this->ah['stay'] as $t) {
            $this->assertSame('proposed', $this->mapping($listing, $t)->status, 'stay-looking products are left for an individual decision');
        }
        $this->assertSame(6, StayActivity::where('action', 'mapping_rejected')->where('actor_user_id', $this->admin->id)->count());
        $this->assertSame(['lines' => 2, 'units' => 5], $this->cutover()->auditTotals($listing)['admission']);

        // Unauthorised users are refused and nothing changes.
        StaySourceMapping::where('event_id', $listing->id)->update(['status' => 'proposed']);
        $viewer = $this->staffWith(['accommodation.view']);
        $this->review($viewer, $listing, ['action' => 'admission_rest'])->assertForbidden();
        $this->assertSame(0, StaySourceMapping::where('event_id', $listing->id)->where('status', 'rejected')->count());
    }

    /** Two old unlinked lines with the SAME label; one already decided individually. */
    private function twoIdenticalLabels(): array
    {
        $second = StayFixtures::order($this->ah['source'], 'paid', [[$this->ah['stay']['tent'], 1]], unlink: true);
        $listing = $this->prepareListing();
        $this->makeReady($listing, $this->admin);
        $a = OrderItem::where('order_id', $this->ah['orders']['unlinked']->id)->firstOrFail();
        $b = OrderItem::where('order_id', $second->id)->firstOrFail();
        $this->assertSame($a->ticket_name, $b->ticket_name);
        $this->review($this->admin, $listing, ['action' => 'decisions', 'decisions' => [$a->id => [
            'decision' => 'import', 'stay_unit_type_id' => $this->typeId($listing, 'tent'), 'stay_period_id' => $this->full($listing), 'reason' => 'Receipt R-1 shows a tent']]])
            ->assertSessionHasNoErrors();

        return [$listing, $a, $b];
    }

    public function test_a_text_group_decides_only_the_exact_reviewed_lines_and_keeps_earlier_decisions(): void
    {
        [$listing, $a, $b] = $this->twoIdenticalLabels();

        // The page offers the group with exactly the still-undecided line.
        $page = $this->actingAs($this->admin)->get(route('admin.accommodation.review', $listing))->assertOk();
        $page->assertSee('name="items[]" value="'.$b->id.'"', false);
        $page->assertDontSee('name="items[]" value="'.$a->id.'"', false);

        $this->review($this->admin, $listing, ['action' => 'text_group', 'text' => $b->ticket_name, 'items' => [$b->id], 'decision' => 'skip', 'reason' => 'Admission line, checked against the ticket'])
            ->assertSessionHasNoErrors()->assertRedirect(route('admin.accommodation.review', $listing));

        $da = StayLegacyDecision::where('order_item_id', $a->id)->firstOrFail();
        $db = StayLegacyDecision::where('order_item_id', $b->id)->firstOrFail();
        $this->assertSame(['import', 'Receipt R-1 shows a tent', 1], [$da->decision, $da->reason, $da->version], 'the earlier decision was overwritten');
        $this->assertSame(['skip', 'Admission line, checked against the ticket', $this->admin->id, null], [$db->decision, $db->reason, (int) $db->decided_by, $db->quantity]);
        $this->assertSame(1, StayActivity::where('action', 'legacy_decision')->where('properties->order_item_id', $b->id)->where('actor_user_id', $this->admin->id)->count());

        // Unauthorised users are refused.
        $this->review($this->staffWith(['accommodation.view']), $listing, ['action' => 'text_group', 'text' => $b->ticket_name, 'items' => [$b->id], 'decision' => 'import', 'reason' => 'x'])->assertForbidden();
        $this->assertSame('skip', $db->fresh()->decision);
    }

    public function test_a_text_group_is_refused_when_a_new_line_arrived_after_the_page_loaded(): void
    {
        [$listing, $a, $b] = $this->twoIdenticalLabels();
        $this->actingAs($this->admin)->get(route('admin.accommodation.review', $listing))->assertOk()->assertSee('name="items[]" value="'.$b->id.'"', false);
        $late = StayFixtures::order($this->ah['source'], 'paid', [[$this->ah['stay']['tent'], 1]], unlink: true); // sold after the page loaded
        $c = OrderItem::where('order_id', $late->id)->firstOrFail();

        $this->review($this->admin, $listing, ['action' => 'text_group', 'text' => $b->ticket_name, 'items' => [$b->id], 'decision' => 'skip', 'reason' => 'Admission line'])
            ->assertSessionHasErrors('text_group');
        $this->assertFalse(StayLegacyDecision::whereIn('order_item_id', [$b->id, $c->id])->exists(), 'nothing may be decided on a group that changed');

        // A forged id that is not part of the group is refused too.
        $this->review($this->admin, $listing, ['action' => 'text_group', 'text' => $b->ticket_name, 'items' => [$a->id, $b->id, $c->id], 'decision' => 'skip', 'reason' => 'Admission line'])
            ->assertSessionHasErrors('text_group');
        $this->assertSame('import', StayLegacyDecision::where('order_item_id', $a->id)->value('decision'));
    }

    public function test_a_product_misclassified_as_admission_can_be_corrected_from_the_screen_without_touching_committed_stays(): void
    {
        $listing = $this->prepareListing();
        $this->makeReady($listing, $this->admin);
        $this->reviewAll($listing, $this->admin);
        $large = $this->mapping($listing, $this->ah['stay']['large']);
        $hut = $this->mapping($listing, $this->ah['stay']['hut']);
        $this->cutover()->applyLegacy($listing, $this->admin);
        $hutStays = StayReservation::where('source_event_ticket_id', $this->ah['stay']['hut']->id)->orderBy('id')->get(['id', 'status', 'stay_unit_id'])->toArray();
        $this->assertNotEmpty($hutStays);

        // Large Tent wrongly classified as admission (no stay applied yet for it... the mixed order has one: release it first).
        StayReservation::where('source_event_ticket_id', $this->ah['stay']['large']->id)->update(['status' => StayReservation::CANCELLED]);
        $this->review($this->admin, $listing, ['action' => 'mappings', 'mappings' => [$large->id => ['status' => 'rejected', 'stay_unit_type_id' => '', 'stay_period_id' => '', 'reason' => 'Looked like a party ticket']]])
            ->assertSessionHasNoErrors();
        $mixedLarge = OrderItem::where('order_id', $this->ah['orders']['mixed']->id)->where('event_ticket_id', $this->ah['stay']['large']->id)->firstOrFail();
        $this->assertFalse($this->cutover()->legacyItems($listing)->contains(fn ($r) => $r['item']->id === $mixedLarge->id));

        // The admission list offers a visible correction form for it.
        $this->actingAs($this->admin)->get(route('admin.accommodation.review', $listing))->assertOk()
            ->assertSee('name="mappings['.$large->id.'][status]"', false)->assertSee('Correct a classification');

        $this->review($this->admin, $listing, ['action' => 'mappings', 'mappings' => [$large->id => ['status' => 'confirmed', 'stay_unit_type_id' => $this->typeId($listing, 'large-tent'), 'stay_period_id' => $this->full($listing), 'reason' => 'It is the 3–4 pax tent']]])
            ->assertSessionHasNoErrors();
        $this->assertSame('confirmed', $large->fresh()->status);
        $this->assertTrue($this->cutover()->legacyItems($listing)->contains(fn ($r) => $r['item']->id === $mixedLarge->id));
        $this->assertSame(1, StayActivity::where('action', 'mapping_confirmed')->where('properties->mapping_id', $large->id)->where('properties->reason', 'It is the 3–4 pax tent')->count());

        // Re-classifying a product whose lines already hold stays is refused; the stays are untouched.
        $this->review($this->admin, $listing, ['action' => 'mappings', 'mappings' => [$hut->id => ['status' => 'rejected', 'stay_unit_type_id' => '', 'stay_period_id' => '', 'reason' => 'oops']]])
            ->assertSessionHasErrors('mappings');
        $this->assertSame('confirmed', $hut->fresh()->status);
        $this->assertSame($hutStays, StayReservation::where('source_event_ticket_id', $this->ah['stay']['hut']->id)->orderBy('id')->get(['id', 'status', 'stay_unit_id'])->toArray());
    }

    public function test_a_renamed_product_with_identical_mapping_fields_needs_an_explicit_acknowledgement(): void
    {
        $listing = $this->prepareListing();
        $this->makeReady($listing, $this->admin);
        $this->reviewAll($listing, $this->admin);
        $this->cutover()->applyLegacy($listing, $this->admin);
        $hut = $this->mapping($listing, $this->ah['stay']['hut']);
        $tent = $this->mapping($listing, $this->ah['stay']['tent']);
        $this->ah['stay']['hut']->update(['name' => 'Accommodation — Bamboo Hut (2–3 pax)']);
        $drifted = fn () => collect($this->blocking($listing))->contains(fn ($b) => str_contains($b, 'changed after review'));
        $this->assertTrue($drifted());
        $same = fn ($m, array $extra = []) => [$m->id => ['status' => 'confirmed', 'stay_unit_type_id' => $m->stay_unit_type_id, 'stay_period_id' => $m->stay_period_id] + $extra];

        // Saving another row never acknowledges the hut's unreviewed change.
        $this->review($this->admin, $listing, ['action' => 'mappings', 'mappings' => $same($tent, ['stay_period_id' => (int) StayPeriod::where('event_id', $listing->id)->where('key', 'night-1')->value('id')])])->assertSessionHasNoErrors();
        $this->assertTrue($drifted(), 'saving another row acknowledged an unreviewed change');
        // Saving the hut with identical fields and no acknowledgement does not either.
        $this->review($this->admin, $listing, ['action' => 'mappings', 'mappings' => $same($hut)])->assertSessionHasNoErrors();
        $this->assertTrue($drifted());

        // The page shows an explicit acknowledgement for the changed product only.
        $this->actingAs($this->admin)->get(route('admin.accommodation.review', $listing))->assertOk()
            ->assertSee('name="mappings['.$hut->id.'][acknowledge]"', false)->assertDontSee('name="mappings['.$tent->id.'][acknowledge]"', false);

        $this->review($this->admin, $listing, ['action' => 'mappings', 'mappings' => $same($hut, ['acknowledge' => '1'])])->assertSessionHasNoErrors();
        $this->assertFalse($drifted());
        $this->assertSame(1, StayActivity::where('action', 'mapping_acknowledged')->where('actor_user_id', $this->admin->id)->where('properties->mapping_id', $hut->id)->count());
        $this->assertSame('Accommodation — Bamboo Hut (2–3 pax)', $hut->fresh()->snapshot['name']);
    }
}
