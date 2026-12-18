<?php

namespace Tests\Feature\Api\V1;

use App\Models\Event;
use App\Models\EventFee;
use App\Models\EventLineup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsMobileApiFixtures;
use Tests\TestCase;

class EventsApiTest extends TestCase
{
    use BuildsMobileApiFixtures, RefreshDatabase;

    public function test_upcoming_lists_only_active_events_soonest_first_with_pagination(): void
    {
        $later = $this->makeEvent(['name' => 'Later Night', 'event_date' => now()->addDays(20)->toDateString()]);
        $sooner = $this->makeEvent(['name' => 'Sooner Night', 'event_date' => now()->addDays(2)->toDateString()]);
        $this->makeEvent(['name' => 'Hidden Draft', 'status' => 'inactive']);
        $this->makeEvent(['name' => 'Archived One', 'status' => Event::ARCHIVED]);
        $this->makeEvent(['name' => 'Ended One', 'status' => Event::ENDED]);

        $response = $this->getJson('/api/v1/events')->assertOk()
            ->assertJsonStructure(['data' => [['id', 'slug', 'name', 'status', 'is_bookable', 'starts_on', 'location', 'cover_image_url', 'price_from']], 'links', 'meta' => ['current_page', 'per_page', 'total', 'last_page']]);

        $this->assertSame(['Sooner Night', 'Later Night'], collect($response->json('data'))->pluck('name')->all());
        $this->assertSame([$sooner->slug, $later->slug], collect($response->json('data'))->pluck('slug')->all());
        $this->assertSame(2, $response->json('meta.total'));

        $page = $this->getJson('/api/v1/events?per_page=1&page=2')->assertOk();
        $this->assertSame(['Later Night'], collect($page->json('data'))->pluck('name')->all());
        $this->assertSame(2, $page->json('meta.last_page'));
    }

    public function test_previous_lists_only_ended_events_newest_first(): void
    {
        $this->makeEvent(['name' => 'Active']);
        $this->makeEvent(['name' => 'Old', 'status' => Event::ENDED, 'event_date' => now()->subDays(40)->toDateString()]);
        $this->makeEvent(['name' => 'Recent', 'status' => Event::ENDED, 'event_date' => now()->subDays(3)->toDateString()]);

        $names = collect($this->getJson('/api/v1/events?when=previous')->assertOk()->json('data'))->pluck('name')->all();

        $this->assertSame(['Recent', 'Old'], $names);
        $this->assertSame('ended', $this->getJson('/api/v1/events?when=previous')->json('data.0.status'));
        $this->assertFalse($this->getJson('/api/v1/events?when=previous')->json('data.0.is_bookable'));
    }

    public function test_search_location_and_date_filters(): void
    {
        $this->makeEvent(['name' => 'Sahel Sunset', 'location' => 'North Coast', 'event_date' => '2030-07-01']);
        $this->makeEvent(['name' => 'Cairo Lights', 'location' => 'Zamalek, Cairo', 'event_date' => '2030-08-01']);

        $this->assertSame(['Sahel Sunset'], collect($this->getJson('/api/v1/events?q=sunset')->json('data'))->pluck('name')->all());
        $this->assertSame(['Cairo Lights'], collect($this->getJson('/api/v1/events?q=zamalek')->json('data'))->pluck('name')->all());
        $this->assertSame(['Cairo Lights'], collect($this->getJson('/api/v1/events?location=cairo')->json('data'))->pluck('name')->all());
        $this->assertSame(['Sahel Sunset'], collect($this->getJson('/api/v1/events?date=2030-07-01')->json('data'))->pluck('name')->all());
        // LIKE wildcards typed by the user are literal.
        $this->assertSame([], $this->getJson('/api/v1/events?q=%25')->json('data'));
    }

    public function test_invalid_filters_are_validation_errors(): void
    {
        $this->getJson('/api/v1/events?per_page=500')->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors('per_page');
        $this->getJson('/api/v1/events?when=everything')->assertStatus(422)->assertJsonValidationErrors('when');
        $this->getJson('/api/v1/events?date=01-07-2030')->assertStatus(422)->assertJsonValidationErrors('date');
    }

    public function test_featured_is_the_next_three_active_events(): void
    {
        foreach (range(1, 5) as $i) {
            $this->makeEvent(['name' => "Night {$i}", 'event_date' => now()->addDays($i)->toDateString()]);
        }

        $this->assertSame(['Night 1', 'Night 2', 'Night 3'], collect($this->getJson('/api/v1/events/featured')->assertOk()->json('data'))->pluck('name')->all());
    }

    public function test_locations_lists_public_event_locations_only(): void
    {
        $this->makeEvent(['location' => 'Cairo']);
        $this->makeEvent(['location' => 'Giza', 'status' => Event::ENDED]);
        $this->makeEvent(['location' => 'Secret Venue', 'status' => 'inactive']);

        $this->assertSame(['Cairo', 'Giza'], $this->getJson('/api/v1/events/locations')->assertOk()->json('data'));
    }

    public function test_event_details_include_public_content_and_ticket_types_with_server_prices(): void
    {
        $event = $this->makeEvent(['name' => 'Details Night', 'description' => '<p>Great <strong>night</strong></p><script>alert(1)</script>', 'house_rules' => "No re-entry\n\n18+ only"]);
        $this->makeTicket($event, ['name' => 'VIP', 'price' => 500, 'max_per_order' => 4]);
        $this->makeTicket($event, ['name' => 'Early', 'price' => 200, 'discount_type' => 'percent', 'discount_value' => 25, 'discount_starts_at' => now()->subHour(), 'discount_ends_at' => now()->addDay()]);
        $this->makeTicket($event, ['name' => 'Couple', 'price' => 600, 'is_couple' => true]);
        $this->makeTicket($event, ['name' => 'Gone', 'price' => 100, 'status' => 'sold_out']);
        $this->makeTicket($event, ['name' => 'Internal Comp', 'price' => 0, 'status' => 'inactive']);
        EventLineup::create(['event_id' => $event->id, 'artist_name' => 'DJ Test', 'sort_order' => 1]);
        EventFee::create(['event_id' => $event->id, 'name' => 'Service', 'fee_type' => 'percentage', 'value' => 5]);

        $response = $this->getJson('/api/v1/events/'.$event->slug)->assertOk()
            ->assertJsonPath('data.name', 'Details Night')
            ->assertJsonPath('data.house_rules', ['No re-entry', '18+ only'])
            ->assertJsonPath('data.lineup.0.artist_name', 'DJ Test')
            ->assertJsonPath('data.fees.0.type', 'percentage')
            ->assertJsonPath('data.price_from.amount', '150.00')
            ->assertJsonPath('data.price_from.currency', 'EGP');

        $this->assertStringNotContainsString('<script', (string) $response->json('data.description_html'));
        $this->assertSame('Great night', $response->json('data.description_text'));

        $types = collect($response->json('data.ticket_types'))->keyBy('name');
        $this->assertSame(['Early', 'VIP', 'Couple', 'Gone'], collect($response->json('data.ticket_types'))->pluck('name')->all()); // active by price, then sold out
        $this->assertFalse($types->has('Internal Comp'));
        $this->assertSame('200.00', $types['Early']['price']['amount']);
        $this->assertSame('150.00', $types['Early']['current_price']['amount']);
        $this->assertSame('-25%', $types['Early']['discount']['label']);
        $this->assertSame(['min' => 1, 'max' => 4, 'step' => 1], $types['VIP']['quantity']);
        $this->assertSame(['min' => 2, 'max' => 2, 'step' => 2], $types['Couple']['quantity']);
        $this->assertSame('sold_out', $types['Gone']['status']);
        $this->assertFalse($types['Gone']['is_available']);
        $this->assertTrue($types['VIP']['is_available']);
    }

    public function test_ticket_types_endpoint_matches_the_event_page(): void
    {
        $event = $this->makeEvent();
        $this->makeTicket($event, ['name' => 'GA', 'price' => 100]);
        $this->makeTicket($event, ['name' => 'Hidden', 'status' => 'inactive']);

        $this->getJson("/api/v1/events/{$event->slug}/ticket-types")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'GA')->assertJsonPath('meta.is_bookable', true);
    }

    public function test_ended_events_show_but_are_not_bookable(): void
    {
        $event = $this->makeEvent(['status' => Event::ENDED]);
        $this->makeTicket($event);

        $this->getJson('/api/v1/events/'.$event->slug)->assertOk()->assertJsonPath('data.is_bookable', false)->assertJsonPath('data.ticket_types.0.is_available', false);
    }

    public function test_inactive_archived_and_unknown_events_are_not_found(): void
    {
        $inactive = $this->makeEvent(['status' => 'inactive']);
        $archived = $this->makeEvent(['status' => Event::ARCHIVED]);

        foreach ([$inactive->slug, $archived->slug, 'does-not-exist'] as $slug) {
            $this->getJson('/api/v1/events/'.$slug)->assertNotFound()->assertExactJson(['message' => 'Not found.', 'code' => 'not_found']);
            $this->getJson("/api/v1/events/{$slug}/ticket-types")->assertNotFound();
        }
    }

    public function test_sold_out_badge_when_every_type_is_sold_out(): void
    {
        $event = $this->makeEvent();
        $this->makeTicket($event, ['status' => 'sold_out']);

        $this->getJson('/api/v1/events')->assertJsonPath('data.0.is_sold_out', true)->assertJsonPath('data.0.is_bookable', false);
    }

    public function test_public_event_payloads_never_contain_internal_fields(): void
    {
        $event = $this->makeEvent();
        $this->makeTicket($event);

        $json = json_encode($this->getJson('/api/v1/events/'.$event->slug)->json());

        foreach (['archived_by', 'status_before_archive', 'created_by', 'revenue', 'orders', 'map_embed', 'sort_order', 'updated_at'] as $field) {
            $this->assertStringNotContainsString('"'.$field.'"', $json, "Leaked field: {$field}");
        }
    }

    public function test_catalogue_is_rate_limited(): void
    {
        for ($i = 0; $i < 120; $i++) {
            $this->getJson('/api/v1/events/locations');
        }

        $this->getJson('/api/v1/events/locations')->assertStatus(429)->assertJsonPath('code', 'too_many_requests');
    }
}
