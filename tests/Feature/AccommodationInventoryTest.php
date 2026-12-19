<?php

namespace Tests\Feature;

use App\Models\Ticket;
use App\Services\Accommodation\AccommodationInventory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Support\BuildsAccommodation;
use Tests\TestCase;

class AccommodationInventoryTest extends TestCase
{
    use BuildsAccommodation, RefreshDatabase;

    private AccommodationInventory $inv;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildAccommodationEvent();
        $this->inv = app(AccommodationInventory::class);
    }

    private function left(): array
    {
        return [
            $this->inv->available($this->hut, $this->night1),
            $this->inv->available($this->hut, $this->night2),
            $this->inv->available($this->hut, $this->fullStay),
        ];
    }

    public function test_the_example_from_the_brief(): void
    {
        $this->assertSame([10, 10, 10], $this->left());
        $this->bookStay($this->hut, $this->night1, 3);
        $this->assertSame([7, 10, 7], $this->left());
        $this->bookStay($this->hut, $this->fullStay, 2);
        $this->assertSame([5, 8, 5], $this->left());
    }

    public function test_night_2_reduces_night_2_and_full_stay_only(): void
    {
        $this->bookStay($this->hut, $this->night2, 4);
        $this->assertSame([10, 6, 6], $this->left());
    }

    public function test_full_stay_reduces_both_nights(): void
    {
        $this->bookStay($this->hut, $this->fullStay, 1);
        $this->assertSame([9, 9, 9], $this->left());
    }

    public function test_non_overlapping_stays_share_the_boundary_and_stay_independent(): void
    {
        // Night 1 and Night 2 do not overlap: every unit can be sold for both nights.
        $this->bookStay($this->hut, $this->night1, 10);
        $this->assertSame([0, 10, 0], $this->left());
        $this->bookStay($this->hut, $this->night2, 10);
        $this->assertSame([0, 0, 0], $this->left());

        // A departure and an arrival at the same instant do not overlap (half-open intervals).
        $back = $this->period('Back to back', '2031-01-01 12:00', '2031-01-01 13:00', 9);
        $this->assertSame(0, \App\Services\Accommodation\AccommodationInventory::maxOverlap([['in' => $this->night1->check_in_at, 'out' => $this->night1->check_out_at, 'qty' => 5]], $back->check_in_at, $back->check_out_at));
    }

    public function test_a_full_stay_needs_the_unit_for_the_whole_period(): void
    {
        $this->bookStay($this->hut, $this->night1, 6);
        $this->bookStay($this->hut, $this->night2, 3);
        // Night 1 is the bottleneck for the full stay.
        $this->assertSame([4, 7, 4], $this->left());
    }

    public function test_canceled_rejected_refunded_and_expired_orders_release_units(): void
    {
        $this->bookStay($this->hut, $this->night1, 2, 'canceled');
        $this->bookStay($this->hut, $this->night1, 2, 'rejected');
        $this->bookStay($this->hut, $this->night1, 2, 'refunded');
        $this->bookStay($this->hut, $this->night1, 2, 'pending_payment', ['payment_timeout_started_at' => now()->subHour(), 'payment_timeout_minutes' => 30]);
        $this->assertSame([10, 10, 10], $this->left());

        $this->bookStay($this->hut, $this->night1, 1, 'pending_payment'); // live hold
        $this->bookStay($this->hut, $this->night1, 1, 'pending_approval');
        $this->assertSame([8, 10, 8], $this->left());

        $deleted = $this->bookStay($this->hut, $this->night1, 1);
        $deleted->delete();
        $this->assertSame([8, 10, 8], $this->left());
    }

    public function test_a_partial_refund_releases_only_the_refunded_unit(): void
    {
        $order = $this->bookStay($this->hut, $this->fullStay, 3, 'partially_refunded');
        $item = $order->items()->first();
        Ticket::create(['order_id' => $order->id, 'order_item_id' => $item->id, 'event_id' => $this->accEvent->id, 'name' => 'Hut', 'status' => 'canceled', 'ticket_number' => 'X1', 'cancellation_source' => 'refund']);
        $this->assertSame([8, 8, 8], $this->left());
    }

    public function test_requests_are_all_or_nothing_and_checked_together(): void
    {
        $this->bookStay($this->hut, $this->night1, 8);
        try {
            $this->inv->assertAvailable([['ticket' => $this->hut, 'period' => $this->night1, 'qty' => 3]]);
            $this->fail('expected a shortage');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Only 2', collect($e->errors())->flatten()->first());
        }
        // 2 for Night 1 fits, but 2 Night 1 + 1 Full Stay in one order does not.
        $this->inv->assertAvailable([['ticket' => $this->hut, 'period' => $this->night1, 'qty' => 2]]);
        $this->expectException(ValidationException::class);
        $this->inv->assertAvailable([['ticket' => $this->hut, 'period' => $this->night1, 'qty' => 2], ['ticket' => $this->hut, 'period' => $this->fullStay, 'qty' => 1]]);
    }

    public function test_legacy_sales_without_a_stay_count_against_every_stay_until_excluded(): void
    {
        $order = $this->bookStay($this->hut, $this->night1, 2);
        $order->items()->update(['accommodation_check_in_at' => null, 'accommodation_check_out_at' => null, 'accommodation_period_id' => null, 'ticket_category' => null]);
        $this->assertSame(2, $this->inv->legacyUnits($this->hut));
        $this->assertSame([8, 8, 8], $this->left());

        $this->hut->forceFill(['legacy_commitments' => AccommodationInventory::LEGACY_EXCLUDED])->save();
        $this->assertSame([10, 10, 10], $this->left());
    }
}
