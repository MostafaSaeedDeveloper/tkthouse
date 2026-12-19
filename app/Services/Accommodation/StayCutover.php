<?php

namespace App\Services\Accommodation;

use App\Models\Event;
use App\Models\EventTicket;
use App\Models\IssuedTicket;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\StayActivity;
use App\Models\StayLegacyDecision;
use App\Models\StayPeriod;
use App\Models\StayReservation;
use App\Models\StaySourceMapping;
use App\Models\StayUnit;
use App\Models\StayUnitType;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Linking an existing standard event (After Hours) to a new accommodation listing, in three separated stages:
 *
 *  1. prepare()   safe draft preparation: discover the source, create/reuse ONE draft listing, unit types, draft periods and
 *                 PROPOSED product mappings. Idempotent and edit-preserving. Never touches the source event, its tickets, orders,
 *                 scanner or customers. A dry run computes the same plan with zero writes.
 *  2. legacy*()   reviewed reconciliation of historical sales: per order item decisions, then attaching reservations to the
 *                 ORIGINAL order items once (never rewriting prices, statuses, tickets, QR codes or messages).
 *  3. activate()  explicit authorised cutover: final checks under lock, retire only the mapped old offers from NEW sales, open
 *                 the listing. pause()/rollback() stop new stay sales without deleting anything.
 *
 * Text and price only ever SUGGEST candidates; stay rights and stock come from ids plus a recorded human decision.
 */
class StayCutover
{
    public const CANDIDATE_PATTERN = '/accommodation|\bhut\b|\btents?\b|camp|glamp|\bstay\b|cabin|bungalow/i';

    private const PAID = ['paid', 'partially_refunded'];
    private const PENDING = ['pending_payment', 'pending_approval', 'on_hold'];

    public function __construct(private readonly StayInventory $inventory, private readonly StaySetup $setup)
    {
    }

    /* ================================================================== 1. discovery + draft preparation */

    /**
     * Resolves the source event without writing anything.
     *
     * @return array{event: ?Event, problems: list<string>, warnings: list<string>}
     */
    public function resolveSource(?string $slug, ?int $sourceId = null): array
    {
        $cfg = config('accommodation.after_hours');
        $problems = [];
        $warnings = [];

        if ($sourceId) {
            $event = Event::query()->find($sourceId);
            if (! $event) {
                return ['event' => null, 'problems' => ["No event with id {$sourceId}."], 'warnings' => []];
            }
            if ($slug && $event->slug !== $slug) {
                return ['event' => null, 'problems' => ["Event {$sourceId} has slug “{$event->slug}”, not “{$slug}”."], 'warnings' => []];
            }
        } else {
            $matches = Event::query()->where('slug', $slug ?: $cfg['source_slug'])->get();
            if ($matches->isEmpty()) {
                return ['event' => null, 'problems' => ['Source event “/events/'.($slug ?: $cfg['source_slug']).'” was not found. Nothing was written.'], 'warnings' => []];
            }
            if ($matches->count() > 1) {
                return ['event' => null, 'problems' => ['More than one event matches the source slug; pass --source-id after verifying it. Nothing was written.'], 'warnings' => []];
            }
            $event = $matches->first();
        }

        if ($event->isAccommodation()) {
            $problems[] = 'The source is itself an accommodation listing.';
        }
        $identity = [];
        if (mb_strtolower(trim($event->name)) !== mb_strtolower($cfg['expected_name'])) {
            $identity[] = "name is “{$event->name}” (expected “{$cfg['expected_name']}”)";
        }
        if ($event->event_date?->format('Y-m-d') !== $cfg['expected_start'] || $event->end_date?->format('Y-m-d') !== $cfg['expected_end']) {
            $identity[] = 'dates are '.$event->event_date?->format('Y-m-d').' → '.($event->end_date?->format('Y-m-d') ?? 'none')." (expected {$cfg['expected_start']} → {$cfg['expected_end']})";
        }
        if (! str_contains(mb_strtolower((string) $event->location), mb_strtolower($cfg['expected_venue']))) {
            $warnings[] = "venue is “{$event->location}” (expected {$cfg['expected_venue']})";
        }
        if ($identity !== []) {
            // An explicitly verified id may differ in display details; a slug lookup may not.
            $sourceId ? array_push($warnings, ...$identity) : array_push($problems, 'Identity check failed: '.implode('; ', $identity).'. Verify the event and pass --source-id. Nothing was written.');
        }

        return ['event' => $problems === [] ? $event : null, 'problems' => $problems, 'warnings' => $warnings];
    }

    /** Candidate accommodation products of the source event (all statuses), with sales evidence. Read-only. */
    public function candidates(Event $source): Collection
    {
        $tickets = EventTicket::query()->where('event_id', $source->id)->orderBy('id')->get();

        return $tickets->map(function (EventTicket $t) use ($source) {
            $nameMatch = (bool) preg_match(self::CANDIDATE_PATTERN, (string) $t->name);
            $evidence = $this->salesEvidence($source, $t);
            if (! $nameMatch) {
                return null;
            }

            return [
                'ticket' => $t,
                'suggested_key' => $this->suggestKey((string) $t->name),
                'capacity' => $this->parseCapacity((string) $t->name),
                'evidence' => $evidence,
            ];
        })->filter()->values();
    }

    /** Order-item evidence by order status (quantities, never order totals); trashed orders included. */
    public function salesEvidence(Event $source, EventTicket $ticket): array
    {
        $items = $this->itemsFor($source, $ticket)->get();
        $byStatus = $items->groupBy(fn ($i) => $i->order?->trashed() ? 'deleted' : ($i->order?->status ?? 'missing_order'))
            ->map(fn ($rows) => (int) $rows->sum('quantity'))->all();

        return [
            'linked_items' => $items->where('event_ticket_id', $ticket->id)->count(),
            'text_only_items' => $items->whereNull('event_ticket_id')->count(),
            'quantity_by_status' => $byStatus,
            'issued_tickets' => IssuedTicket::query()->whereIn('order_item_id', $items->pluck('id'))->count(),
        ];
    }

    /** Order items linked to this product id (evidence; text never links a sale to a product). */
    private function itemsFor(Event $source, EventTicket $ticket)
    {
        return OrderItem::query()->with(['order' => fn ($q) => $q->withTrashed()])->where('event_ticket_id', $ticket->id);
    }

    /**
     * EVERY product of the source event, whatever its name: its current ticket types (all statuses) and product ids that only
     * survive on its order items (deleted products). A product owned by ANOTHER event is never an offer of the source, even when
     * an old source line references it: see foreignProducts(). Read-only. Names only ever SUGGEST what a product is.
     *
     * @return Collection<int, array{id:int, ticket:?EventTicket, name:string, deleted:bool, other_event:bool, looks_like_stay:bool}>
     */
    public function sourceProducts(Event $source): Collection
    {
        $tickets = EventTicket::query()->where('event_id', $source->id)->orderBy('id')->get()->keyBy('id');
        $soldIds = OrderItem::query()->where('event_id', $source->id)->whereNotNull('event_ticket_id')->distinct()->pluck('event_ticket_id')
            ->map(fn ($v) => (int) $v)->reject(fn ($id) => $tickets->has($id))->sort()->values();
        $existing = EventTicket::query()->whereIn('id', $soldIds)->pluck('id')->map(fn ($v) => (int) $v)->all();
        $deleted = $soldIds->reject(fn ($id) => in_array($id, $existing, true))->values();

        return $tickets->map(fn (EventTicket $t) => $this->productRow($t->id, $t, $source))
            ->concat($deleted->map(fn ($id) => $this->productRow($id, null, $source)))->values();
    }

    /**
     * Products owned by another event that old order lines of the source reference (inconsistent data). They are evidence for
     * those lines only: never mapped, retired or restored from this listing, and that event's own sales are never counted.
     *
     * @return Collection<int, array{id:int, ticket:EventTicket, name:string, owner_id:int, owner:string, lines:int, units:int}>
     */
    public function foreignProducts(Event $source): Collection
    {
        $items = OrderItem::query()->where('event_id', $source->id)->whereNotNull('event_ticket_id')
            ->whereIn('event_ticket_id', EventTicket::query()->where('event_id', '!=', $source->id)->select('id'))
            ->get(['id', 'event_ticket_id', 'quantity'])->groupBy('event_ticket_id');
        $tickets = EventTicket::query()->with('event:id,name')->whereIn('id', $items->keys())->orderBy('id')->get();

        return $tickets->map(fn (EventTicket $t) => ['id' => $t->id, 'ticket' => $t, 'name' => (string) $t->name, 'owner_id' => (int) $t->event_id,
            'owner' => (string) ($t->event?->name ?? 'event #'.$t->event_id), 'lines' => $items[$t->id]->count(), 'units' => (int) $items[$t->id]->sum('quantity')])->values();
    }

    /**
     * Mappings of this listing whose product exists but is owned by another event than the listing's source (left by an earlier
     * version, or the product was moved after review). They block every sale status change until released.
     */
    public function foreignMappings(Event $listing, bool $lock = false): Collection
    {
        $q = StaySourceMapping::query()->where('event_id', $listing->id)
            ->whereIn('source_event_ticket_id', EventTicket::query()->where('event_id', '!=', (int) $listing->source_event_id)->select('id'))
            ->with('sourceTicket.event:id,name')->orderBy('id');

        return $lock ? $q->lockForUpdate()->get() : $q->get();
    }

    private function ownerText(?EventTicket $t): string
    {
        return $t ? '#'.$t->id.' “'.$t->name.'” belongs to '.($t->event?->name ?? EventTicket::query()->find($t->id)?->event?->name ?? 'event #'.$t->event_id) : '';
    }

    private function productRow(int $id, ?EventTicket $t, Event $source): array
    {
        $name = $t?->name;
        if ($name === null) {
            $text = (string) OrderItem::query()->where('event_ticket_id', $id)->orderByDesc('id')->value('ticket_name');
            $name = (string) preg_replace('/^'.preg_quote($source->name.' - ', '/').'/u', '', $text) ?: '(deleted product)';
        }

        return ['id' => $id, 'ticket' => $t, 'name' => $name, 'deleted' => $t === null, 'other_event' => $t !== null && (int) $t->event_id !== (int) $source->id,
            'looks_like_stay' => (bool) preg_match(self::CANDIDATE_PATTERN, $name)];
    }

    /** Every order item that belongs to the verified source: sold on it, or sold from one of its products. Trashed orders included. */
    private function auditItemsQuery(Event $source)
    {
        $ownTickets = EventTicket::query()->where('event_id', $source->id)->select('id');

        return OrderItem::query()->with(['order' => fn ($q) => $q->withTrashed()])
            ->where(fn ($q) => $q->where('event_id', $source->id)->orWhereIn('event_ticket_id', $ownTickets));
    }

    private function suggestKey(string $name): string
    {
        $n = mb_strtolower($name);
        if (str_contains($n, 'hut')) {
            return 'hut';
        }
        if (preg_match('/tent/', $n)) {
            $cap = $this->parseCapacity($name);

            return ($cap['max'] ?? 0) >= 3 ? 'large-tent' : 'tent';
        }

        return \Illuminate\Support\Str::slug($name);
    }

    /** "(2–3 pax)" => [min 2, max 3]; "(2 pax)" => [2, 2]. Display suggestion only. */
    public function parseCapacity(string $name): array
    {
        if (preg_match('/(\d+)\s*[–\-]\s*(\d+)\s*(pax|guests|persons|people)/iu', $name, $m)) {
            return ['min' => (int) $m[1], 'max' => (int) $m[2]];
        }
        if (preg_match('/(\d+)\s*(pax|guests|persons|people)/iu', $name, $m)) {
            return ['min' => (int) $m[1], 'max' => (int) $m[1]];
        }

        return ['min' => null, 'max' => null];
    }

    private const LABELS = ['hut' => 'Hut', 'tent' => 'Tent', 'large-tent' => 'Large Tent'];

    /**
     * Creates or reuses the single draft listing and its prepared records. With $dryRun nothing is written (the returned
     * report says what WOULD happen). Safe to run repeatedly and concurrently; never overwrites organiser edits.
     *
     * @return array<string, mixed> report
     */
    public function prepare(?string $slug, ?int $sourceId, bool $dryRun, ?User $actor = null): array
    {
        $report = ['dry_run' => $dryRun, 'created' => [], 'reused' => [], 'skipped' => [], 'changed' => [], 'ambiguous' => [], 'blocked' => [], 'warnings' => []];
        $resolved = $this->resolveSource($slug, $sourceId);
        $report['warnings'] = $resolved['warnings'];
        if (! $resolved['event']) {
            $report['blocked'] = $resolved['problems'];

            return $report;
        }
        $source = $resolved['event'];
        $report['source'] = ['id' => $source->id, 'slug' => $source->slug, 'name' => $source->name, 'dates' => $source->formatted_date_range, 'venue' => $source->location];
        $candidates = $this->candidates($source);
        $report['candidates'] = $candidates->map(fn ($c) => [
            'ticket_id' => $c['ticket']->id, 'name' => $c['ticket']->name, 'price' => (float) $c['ticket']->price, 'current_price' => $c['ticket']->currentPrice(),
            'discount' => $c['ticket']->discount_type ? $c['ticket']->discount_type.' '.$c['ticket']->discount_value : null,
            'max_per_order' => $c['ticket']->max_per_order, 'status' => $c['ticket']->status, 'suggested' => $c['suggested_key'], 'evidence' => $c['evidence'],
        ])->all();

        $byKey = $candidates->groupBy('suggested_key');
        foreach ($byKey as $key => $rows) {
            if ($rows->count() > 1) {
                $report['ambiguous'][] = 'Several source products suggest “'.(self::LABELS[$key] ?? $key).'”: '.$rows->map(fn ($r) => '#'.$r['ticket']->id.' '.$r['ticket']->name)->implode(', ').'. The first active one seeds the unit type; map the others in the review screen.';
            }
        }
        if ($candidates->isEmpty()) {
            $report['blocked'][] = 'No accommodation products were found on the source event.';
        }

        $products = $this->sourceProducts($source);
        $report['products'] = $products->map(fn ($p) => ['id' => $p['id'], 'name' => $p['name'], 'deleted' => $p['deleted'], 'other_event' => $p['other_event'], 'looks_like_stay' => $p['looks_like_stay']])->all();
        foreach ($products->where('deleted', true) as $p) {
            $report['warnings'][] = 'Product #'.$p['id'].' (“'.$p['name'].'”) no longer exists but has sales: classify it in the review.';
        }
        foreach ($this->foreignProducts($source) as $f) {
            $report['warnings'][] = 'Product #'.$f['id'].' (“'.$f['name'].'”) belongs to '.$f['owner'].', not '.$source->name.', but '.$f['lines'].' old line(s) of '
                .$source->name.' reference it: it is never treated as a '.$source->name.' offer. Decide those lines individually in the review.';
        }
        if ($existing = Event::query()->where('setup_key', config('accommodation.after_hours.setup_key'))->first()) {
            foreach ($this->foreignMappings($existing) as $m) {
                $report['warnings'][] = 'Mapping of product '.$this->ownerText($m->sourceTicket).': release it in the review before any cutover step.';
            }
        }

        $setupKey = config('accommodation.after_hours.setup_key');
        $existing = Event::query()->where('setup_key', $setupKey)->first();

        if ($dryRun) {
            $report[$existing ? 'reused' : 'created'][] = 'listing '.($existing ? '#'.$existing->id.' ('.$existing->status.')' : '“'.config('accommodation.after_hours.listing_name').'” (draft)');
            foreach ($byKey as $key => $rows) {
                $exists = $existing && StayUnitType::query()->where('event_id', $existing->id)->where('key', $key)->exists();
                $report[$exists ? 'reused' : 'created'][] = 'unit type '.(self::LABELS[$key] ?? $key);
            }
            foreach ($this->draftPeriodPlan($source) as $p) {
                $exists = $existing && StayPeriod::query()->where('event_id', $existing->id)->where('key', $p['key'])->exists();
                $report[$exists ? 'reused' : 'created'][] = 'period '.$p['name'].' (draft, times to confirm)';
            }
            foreach ($products as $prod) {
                $exists = $existing && StaySourceMapping::query()->where('event_id', $existing->id)->where('source_event_ticket_id', $prod['id'])->exists();
                $report[$exists ? 'reused' : 'created'][] = 'mapping #'.$prod['id'].' “'.$prod['name'].'” → '.($prod['looks_like_stay'] ? (self::LABELS[$this->suggestKey($prod['name'])] ?? $this->suggestKey($prod['name'])).' (proposed)' : 'to classify (looks like admission)');
            }
            if ($existing) {
                $report['changed'] = $this->drift($existing);
            }

            return $this->totals($report);
        }

        if ($products->isEmpty()) {
            return $this->totals($report);
        }

        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                DB::transaction(function () use ($source, $candidates, $products, $byKey, $setupKey, $actor, &$report) {
                    Event::query()->whereKey($source->id)->lockForUpdate()->first(); // serialises concurrent preparation runs
                    $listing = Event::query()->where('setup_key', $setupKey)->lockForUpdate()->first();
                    if ($listing) {
                        $report['reused'][] = 'listing #'.$listing->id.' ('.$listing->status.')'; // status is never reset (a live listing stays live)
                        if ((int) $listing->source_event_id !== (int) $source->id) {
                            throw ValidationException::withMessages(['source' => "Listing #{$listing->id} is linked to event #{$listing->source_event_id}, not #{$source->id}."]);
                        }
                    } else {
                        $listing = $this->createListing($source, $setupKey);
                        $report['created'][] = 'listing #'.$listing->id.' “'.$listing->name.'” (draft, /events/'.$listing->slug.')';
                    }

                    foreach ($byKey as $key => $rows) {
                        $seed = $rows->sortBy(fn ($r) => $r['ticket']->status === 'active' ? 0 : 1)->first();
                        $t = $seed['ticket'];
                        $type = StayUnitType::query()->where('event_id', $listing->id)->where('key', $key)->first();
                        if ($type) {
                            $report['reused'][] = 'unit type '.$type->name;

                            continue;
                        }
                        $type = new StayUnitType([
                            'event_id' => $listing->id, 'key' => $key, 'name' => self::LABELS[$key] ?? $t->name,
                            'capacity_min' => $seed['capacity']['min'], 'capacity_max' => $seed['capacity']['max'],
                            'inventory_target' => null, // true stock is an organiser decision; max per order is NOT inventory
                            'max_per_order' => $t->max_per_order ? (int) $t->max_per_order : null,
                            'status' => 'draft', 'sort_order' => array_search($key, array_keys(self::LABELS), true) !== false ? array_search($key, array_keys(self::LABELS), true) : 9,
                        ]);
                        $type->forceFill(['source_event_ticket_id' => $t->id, 'source_price' => $t->price, 'source_snapshot' => $this->ticketSnapshot($t)])->save();
                        $report['created'][] = 'unit type '.$type->name.' (from #'.$t->id.', list price '.number_format((float) $t->price, 2).' EGP kept as reference)';
                    }

                    foreach ($this->draftPeriodPlan($source) as $i => $p) {
                        if (StayPeriod::query()->where('event_id', $listing->id)->where('key', $p['key'])->exists()) {
                            $report['reused'][] = 'period '.$p['name'];

                            continue;
                        }
                        StayPeriod::query()->create($p + ['event_id' => $listing->id, 'timezone' => $listing->stayTimezone(), 'sales_status' => 'closed', 'is_confirmed' => false, 'sort_order' => $i]);
                        $report['created'][] = 'period '.$p['name'].' '.$p['start_date'].' → '.$p['end_date'].' (times not set, unconfirmed)';
                    }

                    // One mapping per product of the source, whatever its name (new products found by a later run are added as
                    // "to classify"; reviewed mappings are kept as they are, keyed by product id, so a rename never loses them).
                    foreach ($products as $prod) {
                        $mapping = StaySourceMapping::query()->where('event_id', $listing->id)->where('source_event_ticket_id', $prod['id'])->first();
                        if ($mapping) {
                            $report['reused'][] = 'mapping #'.$prod['id'].' ('.$mapping->status.')';
                            if ($mapping->source_fingerprint !== $this->fingerprint($prod['ticket'])) {
                                $report['changed'][] = 'source product #'.$prod['id'].' changed since it was mapped (now “'.$prod['name'].'”'
                                    .($prod['ticket'] ? ', '.number_format((float) $prod['ticket']->price, 2).' EGP, '.$prod['ticket']->status : ', deleted').'): review proposed.';
                            }

                            continue;
                        }
                        $type = $prod['looks_like_stay'] ? StayUnitType::query()->where('event_id', $listing->id)->where('key', $this->suggestKey($prod['name']))->first() : null;
                        $evidence = $prod['ticket'] ? $this->salesEvidence($source, $prod['ticket']) : ['quantity_by_status' => [], 'deleted_product' => true];
                        StaySourceMapping::query()->create([
                            'event_id' => $listing->id, 'source_event_id' => $source->id, 'source_event_ticket_id' => $prod['id'],
                            'stay_unit_type_id' => $type?->id, 'stay_period_id' => null, 'status' => 'proposed',
                            'snapshot' => ($prod['ticket'] ? $this->ticketSnapshot($prod['ticket']) : ['name' => $prod['name'], 'deleted' => true])
                                + ['evidence' => $evidence, 'suggest' => $prod['looks_like_stay'] ? 'stay' : 'admission', 'other_event' => $prod['other_event']],
                            'source_fingerprint' => $this->fingerprint($prod['ticket']),
                        ]);
                        $report['created'][] = 'mapping #'.$prod['id'].' “'.$prod['name'].'” → '.($prod['looks_like_stay'] ? ($type?->name ?? '?').' (proposed; which stay it granted is unknown until reviewed)' : 'to classify (looks like admission)');
                    }

                    StayActivity::record('setup_prepared', ['event_id' => $listing->id, 'actor_user_id' => $actor?->id,
                        'properties' => ['source_event_id' => $source->id, 'created' => count($report['created']), 'reused' => count($report['reused'])]]);
                    $report['listing_id'] = $listing->id;
                });
                break;
            } catch (UniqueConstraintViolationException $e) {
                // A concurrent run created the same record first: start again and reuse it.
                $report = array_merge($report, ['created' => [], 'reused' => [], 'changed' => []]);
                if ($attempt === 2) {
                    throw $e;
                }
            }
        }

        return $this->totals($report);
    }

    private function createListing(Event $source, string $setupKey): Event
    {
        $cfg = config('accommodation.after_hours');
        $slug = $cfg['listing_slug'];
        $n = 2;
        while (Event::query()->where('slug', $slug)->exists()) { // never overwrite an unrelated listing on a collision
            $slug = $cfg['listing_slug'].'-'.$n++;
        }

        $listing = new Event([
            'name' => $cfg['listing_name'],
            'slug' => $slug,
            'event_date' => $source->event_date,
            'end_date' => $source->end_date,
            'event_time' => '00:00:00', // the party start time is NOT a stay time; stay times live on the periods
            'location' => $source->location,
            'map_url' => $source->map_url,
            'map_embed' => $source->map_embed,
            'description' => 'Accommodation at '.($source->location ?: 'the venue').' for '.$source->name.'. Choose a fixed stay, then the type and number of units.',
            'cover_image' => $source->cover_image, // conventional optional cover for the listing card only
            'status' => 'draft',
            'requires_booking_approval' => (bool) $source->requires_booking_approval, // same prepayment approval rule as the source
            'timezone' => config('accommodation.default_timezone', 'Africa/Cairo'),
        ]);
        $listing->forceFill(['event_type' => Event::TYPE_ACCOMMODATION, 'source_event_id' => $source->id, 'setup_key' => $setupKey])->save();

        return $listing;
    }

    /** Night 1 / Night 2 / Full stay from the verified source dates (only for a clean two-night range). Times are left empty. */
    public function draftPeriodPlan(Event $source): array
    {
        $s = $source->event_date?->copy();
        $e = $source->end_date?->copy();
        if (! $s || ! $e || (int) $s->diffInDays($e) !== 2) {
            return [];
        }
        $mid = $s->copy()->addDay();

        return [
            ['key' => 'night-1', 'name' => 'Night 1', 'start_date' => $s->format('Y-m-d'), 'end_date' => $mid->format('Y-m-d')],
            ['key' => 'night-2', 'name' => 'Night 2', 'start_date' => $mid->format('Y-m-d'), 'end_date' => $e->format('Y-m-d')],
            ['key' => 'full-stay', 'name' => 'Full stay', 'start_date' => $s->format('Y-m-d'), 'end_date' => $e->format('Y-m-d')],
        ];
    }

    private function ticketSnapshot(EventTicket $t): array
    {
        return ['name' => $t->name, 'price' => (float) $t->price, 'status' => $t->status, 'max_per_order' => $t->max_per_order,
            'discount_type' => $t->discount_type, 'discount_value' => $t->discount_value, 'captured_at' => now()->toIso8601String()];
    }

    /** State fingerprint of a source product; a deleted product has its own stable fingerprint (so a reviewed deletion is not drift). */
    private function fingerprint(?EventTicket $t): string
    {
        return $t ? hash('sha256', json_encode([$t->name, (string) $t->price, $t->status, $t->max_per_order, $t->discount_type, (string) $t->discount_value]))
            : hash('sha256', 'deleted-product');
    }

    /** Mapping ids whose product changed (or disappeared) since its state was last acknowledged by a reviewer. */
    public function driftedMappingIds(Event $listing): array
    {
        return StaySourceMapping::query()->where('event_id', $listing->id)->with('sourceTicket')->get()
            ->filter(fn ($m) => $m->source_fingerprint !== $this->fingerprint($m->sourceTicket))->pluck('id')->map(fn ($v) => (int) $v)->all();
    }

    /** Proposed changes: source products that changed (or disappeared) since they were reviewed (never applied automatically). */
    public function drift(Event $listing): array
    {
        return StaySourceMapping::query()->where('event_id', $listing->id)->with('sourceTicket')->get()
            ->filter(fn ($m) => $m->source_fingerprint !== $this->fingerprint($m->sourceTicket))
            ->map(fn ($m) => $m->sourceTicket
                ? 'source product #'.$m->source_event_ticket_id.' changed (now “'.$m->sourceTicket->name.'”, '.number_format((float) $m->sourceTicket->price, 2).' EGP, '.$m->sourceTicket->status.')'
                : 'source product #'.$m->source_event_ticket_id.' no longer exists')
            ->values()->all();
    }

    private function totals(array $report): array
    {
        $report['totals'] = collect(['created', 'reused', 'skipped', 'changed', 'ambiguous', 'blocked'])->mapWithKeys(fn ($k) => [$k => count($report[$k])])->all();

        return $report;
    }

    /* ================================================================== 2. mapping + legacy reconciliation */

    /**
     * Confirms, rejects or edits mappings. $rows[mapping_id] = [status, stay_unit_type_id, stay_period_id, reason?, acknowledge?].
     * Ownership is re-checked under lock: a product of another event is never mapped. A reviewed change of a product (rename,
     * price, status, deletion) is accepted ONLY with an explicit acknowledge on that row; saving the row, or any other row, never
     * acknowledges it silently. Changing an already reviewed classification needs a reason, and a product whose lines already
     * hold stays cannot be taken out of accommodation (cancel or reassign those stays first). Every change is audited.
     */
    public function saveMappings(Event $listing, array $rows, User $actor): void
    {
        DB::transaction(function () use ($listing, $rows, $actor) {
            foreach ($rows as $id => $row) {
                $m = StaySourceMapping::query()->where('event_id', $listing->id)->whereKey((int) $id)->lockForUpdate()->first();
                if (! $m) {
                    throw ValidationException::withMessages(['mappings' => 'A mapping does not belong to this listing.']);
                }
                if ($m->retired_at) {
                    continue; // frozen after cutover
                }
                $ticket = EventTicket::query()->with('event:id,name')->lockForUpdate()->find($m->source_event_ticket_id);
                if ($ticket && (int) $ticket->event_id !== (int) $listing->source_event_id) {
                    throw ValidationException::withMessages(['mappings' => 'Product '.$this->ownerText($ticket).', not '.($listing->sourceEvent?->name ?? 'the source event')
                        .'. It cannot be mapped from this listing: use “Release other-event mappings”, then decide its order lines individually.']);
                }
                $status = in_array($row['status'] ?? '', ['proposed', 'confirmed', 'rejected'], true) ? $row['status'] : $m->status;
                $typeId = isset($row['stay_unit_type_id']) && $row['stay_unit_type_id'] !== '' ? (int) $row['stay_unit_type_id'] : null;
                $periodId = isset($row['stay_period_id']) && $row['stay_period_id'] !== '' ? (int) $row['stay_period_id'] : null;
                $reason = trim((string) ($row['reason'] ?? '')) ?: null;
                $ack = filter_var($row['acknowledge'] ?? false, FILTER_VALIDATE_BOOLEAN);
                if ($typeId && ! StayUnitType::query()->where('event_id', $listing->id)->whereKey($typeId)->exists()) {
                    throw ValidationException::withMessages(['mappings' => 'Unit type of another listing.']);
                }
                if ($periodId && ! StayPeriod::query()->where('event_id', $listing->id)->whereKey($periodId)->exists()) {
                    throw ValidationException::withMessages(['mappings' => 'Period of another listing.']);
                }
                if ($status === 'confirmed' && ! $typeId) {
                    throw ValidationException::withMessages(['mappings' => 'Choose the unit type before confirming product #'.$m->source_event_ticket_id.'.']);
                }
                $from = $m->only(['status', 'stay_unit_type_id', 'stay_period_id']);
                if ($m->status !== 'proposed' && $status !== $m->status && ! $reason) {
                    throw ValidationException::withMessages(['mappings' => 'Product #'.$m->source_event_ticket_id.' was already classified as '.($m->status === 'confirmed' ? 'accommodation' : 'admission').': give the reason for correcting it.']);
                }
                if ($m->status === 'confirmed' && $status !== 'confirmed' && ($held = $this->stayCountForProduct($listing, (int) $m->source_event_ticket_id)) > 0) {
                    throw ValidationException::withMessages(['mappings' => 'Product #'.$m->source_event_ticket_id.': '.$held.' stay(s) are already attached to its order lines. Cancel or reassign them from the reservation page before taking it out of accommodation.']);
                }
                $current = $this->fingerprint($ticket);
                $drifted = $m->source_fingerprint !== $current;
                $m->fill(['status' => $status, 'stay_unit_type_id' => $typeId, 'stay_period_id' => $periodId]);
                $acknowledged = $ack && $drifted && $status !== 'proposed';
                if (! $m->isDirty() && ! $acknowledged) {
                    continue;
                }
                $m->forceFill(['version' => $m->version + 1]);
                if ($m->isDirty('status')) {
                    $m->forceFill(['confirmed_by' => $status === 'confirmed' ? $actor->id : null, 'confirmed_at' => $status === 'confirmed' ? now() : null]);
                }
                if ($acknowledged) { // the reviewer looked at the product as it is now
                    $m->forceFill(['source_fingerprint' => $current, 'snapshot' => array_merge((array) $m->snapshot, $ticket ? $this->ticketSnapshot($ticket) : ['name' => $m->snapshot['name'] ?? null, 'deleted' => true])]);
                }
                $m->save();
                $props = ['mapping_id' => $m->id, 'source_event_ticket_id' => $m->source_event_ticket_id, 'from' => $from, 'unit_type_id' => $typeId, 'period_id' => $periodId,
                    'version' => $m->version, 'reason' => $reason, 'acknowledged' => $acknowledged];
                if ($from !== $m->only(['status', 'stay_unit_type_id', 'stay_period_id'])) {
                    StayActivity::record('mapping_'.$status, ['event_id' => $listing->id, 'actor_user_id' => $actor->id, 'properties' => $props]);
                }
                if ($acknowledged) {
                    StayActivity::record('mapping_acknowledged', ['event_id' => $listing->id, 'actor_user_id' => $actor->id, 'properties' => $props + ['now' => $ticket ? $this->ticketSnapshot($ticket) : ['deleted' => true]]]);
                }
            }
        });
    }

    /** Stays (held, confirmed, in/out, paid conflict) attached to the source lines of one product. */
    private function stayCountForProduct(Event $listing, int $ticketId): int
    {
        $now = now();

        return StayReservation::query()->where('event_id', $listing->id)
            ->whereIn('order_item_id', OrderItem::query()->where('event_ticket_id', $ticketId)->select('id'))
            ->where(fn ($q) => $q->whereIn('status', [StayReservation::CONFIRMED, StayReservation::CHECKED_IN, StayReservation::CHECKED_OUT, StayReservation::CONFLICT])
                ->orWhere(fn ($h) => $h->where('status', StayReservation::HELD)->where(fn ($e) => $e->whereNull('hold_expires_at')->orWhere('hold_expires_at', '>', $now))))
            ->count();
    }

    /**
     * Resolution for mappings that point at another event's product: each is removed (audited). If an earlier version retired
     * that product, it gets back exactly the status it had before (only from "inactive", nothing else is touched).
     */
    public function releaseForeignMappings(Event $listing, User $actor): int
    {
        return DB::transaction(function () use ($listing, $actor) {
            $this->inventory->lockListings([$listing->id]);
            $n = 0;
            foreach ($this->foreignMappings($listing, lock: true) as $m) {
                $ticket = EventTicket::query()->lockForUpdate()->find($m->source_event_ticket_id);
                $restored = null;
                if ($m->retired_at && $ticket && $ticket->status === 'inactive' && $m->status_before_retire && $m->status_before_retire !== 'inactive') {
                    $ticket->forceFill(['status' => $m->status_before_retire])->save();
                    $restored = $m->status_before_retire;
                }
                StayActivity::record('foreign_mapping_released', ['event_id' => $listing->id, 'actor_user_id' => $actor->id, 'properties' => [
                    'mapping_id' => $m->id, 'source_event_ticket_id' => $m->source_event_ticket_id, 'owner_event_id' => $ticket?->event_id,
                    'mapping' => $m->only(['status', 'stay_unit_type_id', 'stay_period_id']), 'was_retired' => (bool) $m->retired_at, 'status_restored' => $restored]]);
                $m->delete();
                $n++;
            }

            return $n;
        });
    }

    /** Bulk-confirms every PROPOSED mapping that already has a unit type (one reviewed confirmation). */
    public function confirmProposed(Event $listing, User $actor): int
    {
        $foreign = $this->foreignMappings($listing)->pluck('id')->all();
        $rows = StaySourceMapping::query()->where('event_id', $listing->id)->where('status', 'proposed')->whereNotNull('stay_unit_type_id')
            ->whereNotIn('id', $foreign ?: [0])->get()->mapWithKeys(fn ($m) => [$m->id => ['status' => 'confirmed', 'stay_unit_type_id' => $m->stay_unit_type_id, 'stay_period_id' => $m->stay_period_id]])->all();
        $this->saveMappings($listing, $rows, $actor);

        return count($rows);
    }

    /**
     * Classifies every remaining "to classify" product whose name does NOT look like accommodation as admission (not a stay),
     * in one reviewed, audited step. Products that look like stays, deleted products and other-event products are left for an
     * individual decision. Returns the number of products classified.
     */
    public function markRemainingAsAdmission(Event $listing, User $actor): int
    {
        $source = $listing->sourceEvent;
        if (! $source) {
            return 0;
        }
        $plain = $this->sourceProducts($source)->filter(fn ($p) => ! $p['looks_like_stay'] && ! $p['deleted'] && ! $p['other_event'])->pluck('id')->all();
        $rows = StaySourceMapping::query()->where('event_id', $listing->id)->where('status', 'proposed')->whereIn('source_event_ticket_id', $plain)
            ->get()->mapWithKeys(fn ($m) => [$m->id => ['status' => 'rejected', 'stay_unit_type_id' => null, 'stay_period_id' => null]])->all();
        $this->saveMappings($listing, $rows, $actor);

        return count($rows);
    }

    /**
     * The audit of historical sales: ONE row per order item of the verified source (sold on it, or from one of its products),
     * except lines of products a reviewer classified as admission (those are only counted, see auditTotals()). Each item id and
     * its quantity appear once, mixed admission + stay orders included. Text and price never link a line to a product.
     *
     * Row: item, order, status, category (paid | pending | partial_refund | closed), state (stay | unclassified | orphan |
     * mismatch), mapping, quantity, entitled (proven remaining quantity or null when it cannot be proven) + basis_text, decision,
     * target (units the line should hold now), covered (unit indexes holding a valid commitment), applied, stale, proposed.
     */
    public function legacyItems(Event $listing): Collection
    {
        $source = $listing->sourceEvent;
        if (! $source) {
            return collect();
        }
        $mappings = StaySourceMapping::query()->where('event_id', $listing->id)->with(['sourceTicket', 'period', 'unitType'])->get()->keyBy('source_event_ticket_id');
        $admissionIds = $mappings->where('status', 'rejected')->keys()->map(fn ($v) => (int) $v)->all();
        $decisions = StayLegacyDecision::query()->where('event_id', $listing->id)->get()->keyBy('order_item_id');
        $products = $this->sourceProducts($source)->keyBy('id');
        $items = $this->auditItemsQuery($source)->with('issuedTickets')
            ->where(fn ($q) => $q->whereNull('event_ticket_id')->orWhereNotIn('event_ticket_id', $admissionIds ?: [0]))
            ->orderBy('id')->get();
        // Owners of referenced products that are NOT the source's own (evidence for inconsistent lines).
        $owners = EventTicket::query()->with('event:id,name')->whereIn('id', $items->pluck('event_ticket_id')->filter()->unique())
            ->where('event_id', '!=', $source->id)->get()->keyBy('id');
        $reservations = StayReservation::query()->whereIn('order_item_id', $items->pluck('id'))->get(['id', 'order_item_id', 'unit_index', 'status', 'hold_expires_at', 'stay_unit_type_id', 'stay_period_id'])->groupBy('order_item_id');

        return $items->map(fn (OrderItem $item) => $this->auditRow($listing, $source, $item, $mappings, $decisions->get($item->id), $products, $owners, $reservations->get($item->id, collect())))
            ->values();
    }

    private function auditRow(Event $listing, Event $source, OrderItem $item, Collection $mappings, ?StayLegacyDecision $decision, Collection $products, Collection $owners, Collection $reservations): array
    {
        $order = $item->order;
        $status = $order?->trashed() ? 'deleted' : ($order?->status ?? 'missing');
        $category = $this->category($status);
        $foreign = $item->event_ticket_id ? $owners->get((int) $item->event_ticket_id) : null;
        $mapping = $item->event_ticket_id && ! $foreign ? $mappings->get($item->event_ticket_id) : null;
        $state = match (true) {
            $item->event_ticket_id === null => 'orphan',
            $foreign !== null || (int) $item->event_id !== (int) $source->id => 'mismatch',
            $mapping?->status === 'confirmed' => 'stay',
            default => 'unclassified',
        };
        $ent = $this->entitlement($item, $order, $category);
        $basisText = $ent['basis'];
        if ($foreign) {
            $basisText = 'Product '.$this->ownerText($foreign).', not '.$source->name.': this '.$source->name.' line references it. Decide it explicitly with the record you checked. '.$basisText;
        } elseif ((int) $item->event_id !== (int) $source->id) {
            $basisText = 'Sold on event #'.$item->event_id.' from a '.$source->name.' product. '.$basisText;
        }
        $terms = $decision?->decision === 'import' ? $this->terms($state, $mapping, $decision->stay_period_id) : null;
        $basis = $this->basis($item, $category, $ent['quantity'], $decision?->decision, $terms);
        $target = $category === 'closed' ? 0 : ($decision?->decision === 'import' ? ($decision->quantity ?? $ent['quantity'] ?? 0) : 0);
        $expected = $decision?->decision === 'import' ? [(int) $decision->stay_unit_type_id, (int) $decision->stay_period_id] : null;
        $cov = $this->coverageOf($reservations, $expected);
        $stale = $decision && $decision->decision !== 'pending' && $decision->basis !== null && $decision->basis !== $basis;
        $periodId = $decision?->stay_period_id ?? $mapping?->stay_period_id;
        if ($stale && $decision?->decision === 'import' && ! $decision->reason && $mapping?->stay_period_id) {
            $periodId = $mapping->stay_period_id; // it followed its product: the re-review starts from the corrected product (exceptions carry a reason and keep theirs)
        }
        $good = array_values(array_diff($cov['valid'], $cov['wrong']));

        return [
            'item' => $item, 'order' => $order, 'status' => $status, 'category' => $category, 'state' => $state, 'mapping' => $mapping, 'foreign' => $foreign,
            'linked' => $state === 'stay', 'quantity' => (int) $item->quantity, 'entitled' => $ent['quantity'], 'basis_text' => $basisText,
            'decision' => $decision, 'target' => (int) $target, 'covered' => $cov['valid'], 'handled' => $cov['handled'],
            'applied' => count(array_filter($good, fn ($i) => $i <= $target)), 'excess' => array_values(array_filter($cov['valid'], fn ($i) => $i > $target)),
            'wrong_terms' => array_values(array_filter($cov['wrong'], fn ($i) => $i <= $target)),
            'stale' => $stale, 'period_id' => $periodId, 'unit_type_id' => $decision?->stay_unit_type_id ?? $mapping?->stay_unit_type_id,
            'tickets' => $item->issuedTickets->pluck('ticket_number')->all(),
            // A default PROPOSAL only; nothing is granted until a decision is saved. Uncertain lines always need a person.
            'proposed' => match (true) {
                $category === 'closed' => 'skip',
                $state !== 'stay' => 'review',
                $ent['quantity'] === null => 'review',
                $periodId === null => 'review',
                default => 'import',
            },
        ];
    }

    private function category(string $status): string
    {
        return match (true) {
            $status === 'partially_refunded' => 'partial_refund',
            in_array($status, self::PAID, true) => 'paid',
            in_array($status, self::PENDING, true) => 'pending',
            default => 'closed',
        };
    }

    /**
     * The remaining stay entitlement of a line that can be PROVEN from the records, or null. Refunds only reduce it when the
     * refunded units are identified by their refund-cancelled tickets; an amount-only partial refund or an administrative
     * cancellation leaves it unproven (a reviewer must record the quantity and the reason).
     *
     * @return array{quantity: ?int, basis: string}
     */
    public function entitlement(OrderItem $item, ?Order $order, ?string $category = null): array
    {
        $category ??= $this->category($order?->trashed() ? 'deleted' : ($order?->status ?? 'missing'));
        $qty = (int) $item->quantity;
        if ($category === 'closed') {
            return ['quantity' => 0, 'basis' => 'Order closed (refunded, cancelled, rejected, expired or deleted).'];
        }
        if ($category === 'pending') {
            return ['quantity' => $qty, 'basis' => 'Order awaiting payment: the units are held until it is paid or closes.'];
        }
        $tickets = \App\Models\Ticket::query()->where('order_item_id', $item->id)->get(['id', 'status', 'cancellation_source', 'canceled_by_refund_id']);
        $refunded = $tickets->filter(fn ($t) => $t->isRefundCanceled())->count();
        $otherCanceled = $tickets->filter(fn ($t) => $t->status === 'canceled' && ! $t->isRefundCanceled())->count();
        $complete = $tickets->count() === $qty;

        if ($otherCanceled > 0) {
            return ['quantity' => null, 'basis' => "{$otherCanceled} ticket(s) of this line were cancelled by staff: record the remaining quantity and why."];
        }
        if ($refunded > 0) {
            return $complete
                ? ['quantity' => $qty - $refunded, 'basis' => "{$refunded} of {$qty} unit(s) refunded with their tickets."]
                : ['quantity' => null, 'basis' => 'Some units were refunded but not every unit has a ticket: record the remaining quantity and why.'];
        }
        if ($category === 'paid') {
            return ['quantity' => $qty, 'basis' => 'Paid in full.'];
        }
        // Partially refunded order, nothing refunded on this line's tickets: proven only if the refunds named their tickets.
        $refundsNamedTickets = $order && \App\Models\PaymentRefundTicket::query()
            ->whereIn('ticket_id', \App\Models\Ticket::query()->where('order_id', $order->id)->select('id'))->exists();

        return $refundsNamedTickets && $complete
            ? ['quantity' => $qty, 'basis' => 'The order’s refunds were for other tickets; this line is intact.']
            : ['quantity' => null, 'basis' => 'Partially refunded by amount: nothing shows which units remain. Record the remaining quantity and why.'];
    }

    /**
     * The terms an import decision grants, as reviewed: for a line of a confirmed product, the product's unit type and whether
     * the stay follows the product ("product"), was chosen per order because the product names no stay ("order"), or is a
     * documented exception for this order ("exception"). A line without a verified product carries its own explicit terms.
     */
    private function terms(string $state, ?StaySourceMapping $mapping, ?int $periodId): array
    {
        if ($state !== 'stay' || ! $mapping) {
            return ['own'];
        }
        $mp = $mapping->stay_period_id ? (int) $mapping->stay_period_id : null;

        return [(int) $mapping->stay_unit_type_id, match (true) {
            $mp === null => 'order:'.(int) $periodId,
            $mp === (int) $periodId => 'product:'.$mp,
            default => 'exception:'.(int) $periodId,
        }];
    }

    /**
     * Fingerprint of what a decision relied on: product link, quantity, the proven entitlement, the payment state that justified
     * it and the terms it grants. An import only depends on open vs closed (a pending import that is paid keeps its terms); a
     * skip depends on the exact state (a line skipped as unpaid that gets paid must be reviewed again).
     */
    private function basis(OrderItem $item, string $category, ?int $entitled, ?string $decision = null, ?array $terms = null): string
    {
        $state = $decision === 'import' ? ($category === 'closed' ? 'closed' : 'open') : $category;

        return hash('sha256', json_encode([(int) $item->event_ticket_id, (int) $item->event_id, (int) $item->quantity, $state, $entitled, $decision === 'import' ? $terms : null]));
    }

    /**
     * Unit indexes of an item by what their reservation row proves: valid commitments (held, confirmed, checked in/out, paid
     * conflict), handled by staff (cancelled, no-show: never re-created), and re-acquirable (expired or released holds). With the
     * reviewed terms [unit type, period], a valid row with OTHER terms is listed in "wrong" (it does not fulfil the decision and
     * is never silently replaced), and a cancelled row with other terms is re-acquirable (staff cancelled it to replace it).
     *
     * @return array{valid: list<int>, wrong: list<int>, handled: list<int>, lapsed: array<int, int>}
     */
    private function coverageOf(Collection $rows, ?array $expected = null): array
    {
        $out = ['valid' => [], 'wrong' => [], 'handled' => [], 'lapsed' => []];
        foreach ($rows as $r) {
            $match = $expected === null || [(int) $r->stay_unit_type_id, (int) $r->stay_period_id] === $expected;
            $liveHold = $r->status === StayReservation::HELD && ($r->hold_expires_at === null || $r->hold_expires_at->isFuture());
            if ($liveHold || in_array($r->status, [StayReservation::CONFIRMED, StayReservation::CHECKED_IN, StayReservation::CHECKED_OUT, StayReservation::CONFLICT], true)) {
                $out['valid'][] = (int) $r->unit_index;
                if (! $match && $r->status !== StayReservation::CONFLICT) {
                    $out['wrong'][] = (int) $r->unit_index;
                }
            } elseif (in_array($r->status, [StayReservation::CANCELLED, StayReservation::NO_SHOW], true) && ($match || $r->status === StayReservation::NO_SHOW)) {
                $out['handled'][] = (int) $r->unit_index;
            } else {
                $out['lapsed'][(int) $r->unit_index] = $r->id;
            }
        }
        sort($out['valid']);
        sort($out['wrong']);

        return $out;
    }

    private function coverage(int $itemId, bool $lock = false, ?array $expected = null): array
    {
        $rows = StayReservation::query()->where('order_item_id', $itemId)->when($lock, fn ($q) => $q->lockForUpdate())
            ->get(['id', 'unit_index', 'status', 'hold_expires_at', 'stay_unit_type_id', 'stay_period_id']);

        return $this->coverageOf($rows, $expected);
    }

    /**
     * Records reviewed decisions. $rows[order_item_id] = [decision: import|skip|pending, stay_period_id?, stay_unit_type_id?,
     * quantity?, reason?]. Rules: closed orders are never imported; a line must come from a confirmed stay product, or (no product
     * link / other event) name its unit type explicitly; when the remaining quantity cannot be proven, or the reviewer departs from
     * the proven one, the quantity AND a reason are required; declining an open stay obligation needs a reason. Every decision
     * stores the state it relied on, so a later change makes it stale instead of being applied blindly.
     */
    public function saveDecisions(Event $listing, array $rows, User $actor, bool $onlyUndecided = false): int
    {
        $eligible = $this->legacyItems($listing)->keyBy(fn ($r) => $r['item']->id);
        $n = 0;
        DB::transaction(function () use ($listing, $rows, $actor, $eligible, $onlyUndecided, &$n) {
            foreach ($rows as $itemId => $row) {
                $entry = $eligible->get((int) $itemId);
                if (! $entry) {
                    throw ValidationException::withMessages(['decisions' => 'Order item #'.$itemId.' is not an open line of this listing’s source (admission lines are excluded by their product).']);
                }
                $label = 'Item #'.$itemId;
                $decision = in_array($row['decision'] ?? '', ['import', 'skip', 'pending'], true) ? $row['decision'] : 'pending';
                $periodId = isset($row['stay_period_id']) && $row['stay_period_id'] !== '' ? (int) $row['stay_period_id'] : $entry['period_id'];
                $typeId = isset($row['stay_unit_type_id']) && $row['stay_unit_type_id'] !== '' ? (int) $row['stay_unit_type_id'] : null;
                $quantity = isset($row['quantity']) && $row['quantity'] !== '' && $row['quantity'] !== null ? (int) $row['quantity'] : null;
                $reason = trim((string) ($row['reason'] ?? $row['notes'] ?? '')) ?: null;

                if ($periodId && ! StayPeriod::query()->where('event_id', $listing->id)->whereKey($periodId)->exists()) {
                    throw ValidationException::withMessages(['decisions' => 'Period of another listing.']);
                }
                if ($typeId && ! StayUnitType::query()->where('event_id', $listing->id)->whereKey($typeId)->exists()) {
                    throw ValidationException::withMessages(['decisions' => 'Unit type of another listing.']);
                }
                if ($decision === 'import') {
                    if ($entry['category'] === 'closed') {
                        throw ValidationException::withMessages(['decisions' => "{$label} belongs to a closed order and is never imported."]);
                    }
                    if ($entry['state'] === 'unclassified') {
                        throw ValidationException::withMessages(['decisions' => "{$label}: classify its product #{$entry['item']->event_ticket_id} first (stay or admission)."]);
                    }
                    if ($entry['state'] === 'stay') {
                        $typeId = (int) $entry['mapping']->stay_unit_type_id; // a linked line always follows its reviewed product
                    } elseif (! $typeId) {
                        throw ValidationException::withMessages(['decisions' => "{$label} has no verified product link: choose its unit type explicitly."]);
                    }
                    if (! $periodId) {
                        throw ValidationException::withMessages(['decisions' => "{$label}: choose the stay it bought."]);
                    }
                    if ($quantity !== null && ($quantity < 0 || $quantity > $entry['quantity'])) {
                        throw ValidationException::withMessages(['decisions' => "{$label}: the remaining quantity must be between 0 and {$entry['quantity']}."]);
                    }
                    if ($entry['entitled'] === null && $quantity === null) {
                        throw ValidationException::withMessages(['decisions' => "{$label}: the remaining quantity cannot be proven ({$entry['basis_text']}) Record it with a reason."]);
                    }
                    if (($entry['entitled'] === null || ($quantity !== null && $quantity !== $entry['entitled']) || $entry['state'] !== 'stay') && ! $reason) {
                        throw ValidationException::withMessages(['decisions' => "{$label}: give the reason for this decision (what record proves it)."]);
                    }
                    $mp = $entry['state'] === 'stay' ? $entry['mapping']->stay_period_id : null;
                    if ($mp && (int) $mp !== (int) $periodId && ! $reason) {
                        throw ValidationException::withMessages(['decisions' => "{$label}: its product grants another stay. Record why this order is an exception (what record proves it)."]);
                    }
                } elseif ($decision === 'skip' && $entry['category'] !== 'closed' && ! $reason) {
                    throw ValidationException::withMessages(['decisions' => "{$label} is a paid or pending order line: give the reason for granting no stay."]);
                }

                $existing = StayLegacyDecision::query()->where('event_id', $listing->id)->where('order_item_id', (int) $itemId)->lockForUpdate()->first();
                if ($onlyUndecided && $existing && $existing->decision !== 'pending') {
                    throw ValidationException::withMessages(['text_group' => "{$label} was decided by someone else meanwhile. Reload the page; nothing was saved."]);
                }
                $changes = ['decision' => $decision, 'stay_period_id' => $periodId, 'stay_unit_type_id' => $decision === 'import' ? $typeId : null,
                    'quantity' => $decision === 'import' ? $quantity : null];
                $changed = ! $existing || collect($changes)->contains(fn ($v, $k) => (string) $existing->{$k} !== (string) $v);
                // A line that already holds stays can be re-decided (e.g. a unit refunded later), never silently: the reason is
                // recorded, and its existing stays are only changed by staff from the reservation page (excess / other terms block).
                if ($entry['covered'] !== [] && ($changed || $entry['stale']) && ! $reason) {
                    throw ValidationException::withMessages(['decisions' => "{$label} already holds ".count($entry['covered']).' stay(s): give the reason for changing its decision.']);
                }
                $terms = $decision === 'import' ? $this->terms($entry['state'], $entry['mapping'], $periodId) : null;
                $record = StayLegacyDecision::query()->updateOrCreate(['event_id' => $listing->id, 'order_item_id' => (int) $itemId], $changes + [
                    'reason' => $reason ? mb_substr($reason, 0, 500) : $existing?->reason, 'notes' => $existing?->notes,
                    'basis' => $this->basis($entry['item'], $entry['category'], $entry['entitled'], $decision, $terms),
                    'version' => ($existing?->version ?? 0) + 1, 'decided_by' => $actor->id, 'decided_at' => now(),
                ]);
                StayActivity::record('legacy_decision', ['event_id' => $listing->id, 'actor_user_id' => $actor->id, 'order_id' => $entry['item']->order_id,
                    'properties' => ['order_item_id' => (int) $itemId, 'version' => $record->version, 'from' => $existing?->only(['decision', 'stay_period_id', 'stay_unit_type_id', 'quantity']),
                        'to' => $changes, 'reason' => $record->reason, 'proven_entitlement' => $entry['entitled']]]);
                $n++;
            }
        });

        return $n;
    }

    /**
     * The groups the review page offers: open lines WITHOUT a product link and WITHOUT a decision yet, by their exact snapshot
     * text. Decided lines (imports, skips, reasons) are never part of a group.
     *
     * @return Collection<string, Collection> text => rows
     */
    public function textGroups(Collection $items): Collection
    {
        return $items->filter(fn ($r) => $r['state'] === 'orphan' && $r['category'] !== 'closed' && (! $r['decision'] || $r['decision']->decision === 'pending') && $r['covered'] === [])
            ->groupBy(fn ($r) => (string) $r['item']->ticket_name);
    }

    /**
     * One reviewed decision for EXACTLY the lines the reviewer saw in a text group ($itemIds, posted by the page). If the group
     * changed since the page loaded (a new line with that text, a line decided meanwhile, a forged id), nothing is saved and the
     * reviewer must reload. Import needs a unit type, a stay and a reason like any other unlinked line; lines whose quantity
     * cannot be proven make the whole group refuse (decide those one by one). Audited per line.
     */
    public function decideTextGroup(Event $listing, string $text, array $itemIds, array $row, User $actor): int
    {
        $reviewed = collect($itemIds)->map(fn ($v) => (int) $v)->filter()->unique()->sort()->values()->all();
        $now = ($this->textGroups($this->legacyItems($listing))->get($text) ?? collect())->map(fn ($r) => (int) $r['item']->id)->sort()->values()->all();
        if ($reviewed === [] || $reviewed !== $now) {
            $new = array_diff($now, $reviewed);
            throw ValidationException::withMessages(['text_group' => 'The lines with “'.$text.'” changed since the page was loaded'
                .($new ? ' (new or undecided: #'.implode(', #', $new).')' : '').'. Nothing was saved: reload the page and review them again.']);
        }

        return $this->saveDecisions($listing, array_fill_keys($reviewed, $row), $actor, onlyUndecided: true);
    }

    /** Saves the default proposal of every undecided (or stale) line whose proposal is import or skip: one bulk confirmation. */
    public function acceptProposals(Event $listing, User $actor): int
    {
        $rows = $this->legacyItems($listing)->filter(fn ($r) => (! $r['decision'] || $r['stale']) && in_array($r['proposed'], ['import', 'skip'], true) && $r['applied'] === 0)
            ->mapWithKeys(fn ($r) => [$r['item']->id => ['decision' => $r['proposed'], 'stay_period_id' => $r['period_id']]])->all();

        return $rows ? $this->saveDecisions($listing, $rows, $actor) : 0;
    }

    /**
     * Attaches reservations to the ORIGINAL order items for every "import" decision. Per line, under locks (order, item, decision,
     * mapping, the line's reservations, then the units), everything is READ AGAIN: payment state, entitlement and the decision's
     * basis. A line that changed since review is not applied (stale). Unit indexes 1..verified quantity are reconciled one by one:
     * a valid commitment or a staff-handled row is left alone, a lapsed hold is re-acquired, a missing index is created; indexes
     * above the entitlement are reported, never silently cancelled. Paid lines become confirmed stays, pending lines hold their
     * unit. Re-runs change nothing. Orders, payments, prices, tickets, QR codes, PDFs and messages are never touched.
     *
     * @return array{applied: int, already: int, conflicts: list<string>, skipped: int}
     */
    public function applyLegacy(Event $listing, User $actor): array
    {
        $out = ['applied' => 0, 'already' => 0, 'conflicts' => [], 'skipped' => 0];
        $source = $listing->sourceEvent;
        $decisions = StayLegacyDecision::query()->where('event_id', $listing->id)->where('decision', 'import')->orderBy('order_item_id')->get();
        $out['skipped'] = StayLegacyDecision::query()->where('event_id', $listing->id)->where('decision', '!=', 'import')->count();

        foreach ($decisions as $d) {
            try {
                DB::transaction(function () use ($listing, $source, $d, $actor, &$out) {
                    $this->inventory->lockListings([$listing->id]); // lock order: listing first, like checkout
                    $item = OrderItem::query()->lockForUpdate()->find($d->order_item_id);
                    $order = $item ? Order::withTrashed()->lockForUpdate()->find($item->order_id) : null;
                    $d = StayLegacyDecision::query()->lockForUpdate()->find($d->id);
                    if (! $item || ! $order || ! $d || $d->decision !== 'import') {
                        return;
                    }
                    $item->setRelation('order', $order);
                    $category = $this->category($order->trashed() ? 'deleted' : (string) $order->status);
                    $ent = $this->entitlement($item, $order, $category);
                    // Re-read the product and its mapping under lock: ownership and the reviewed terms must still hold.
                    $mapping = null;
                    $state = $item->event_ticket_id === null ? 'orphan' : 'mismatch';
                    if ($item->event_ticket_id) {
                        $ticket = EventTicket::query()->lockForUpdate()->find($item->event_ticket_id);
                        $mapping = StaySourceMapping::query()->where('event_id', $listing->id)->where('source_event_ticket_id', $item->event_ticket_id)->lockForUpdate()->first();
                        $owned = ! $ticket || (int) $ticket->event_id === (int) $source?->id;
                        if ($mapping && ! $owned) {
                            throw ValidationException::withMessages(['apply' => 'it has a mapping to product '.$this->ownerText($ticket).'. Release other-event mappings first.']);
                        }
                        if ($owned && (int) $item->event_id === (int) $source?->id) {
                            $state = $mapping?->status === 'confirmed' ? 'stay' : 'unclassified';
                        }
                        if ($state === 'unclassified') {
                            throw ValidationException::withMessages(['apply' => 'its product mapping is no longer confirmed.']);
                        }
                    }
                    $terms = $this->terms($state, $state === 'stay' ? $mapping : null, $d->stay_period_id);
                    if ($d->basis !== $this->basis($item, $category, $ent['quantity'], 'import', $terms)) {
                        throw ValidationException::withMessages(['apply' => 'changed since it was reviewed (now '.$order->status.'; '.$ent['basis'].' The product’s reviewed type or stay may have changed too.) Review it again.']);
                    }
                    if ($category === 'closed') {
                        throw ValidationException::withMessages(['apply' => 'the order is now '.$order->status.' and was not imported.']);
                    }
                    $period = StayPeriod::query()->where('event_id', $listing->id)->find($d->stay_period_id);
                    $type = StayUnitType::query()->where('event_id', $listing->id)->find($d->stay_unit_type_id);
                    if (! $period || ! $period->hasTimes() || ! $type) {
                        throw ValidationException::withMessages(['apply' => 'its stay period needs confirmed dates and times first.']);
                    }
                    $target = (int) ($d->quantity ?? $ent['quantity'] ?? 0);
                    $cov = $this->coverage($item->id, lock: true, expected: [(int) $type->id, (int) $period->id]);
                    if ($wrong = array_filter($cov['wrong'], fn ($i) => $i <= $target)) {
                        $out['conflicts'][] = 'Item #'.$item->id.' (order '.$order->order_number.'): unit(s) '.implode(', ', $wrong).' hold different terms than reviewed ('
                            .$type->name.', '.$period->name.'). Cancel them from the reservation page, then apply again; nothing was replaced automatically.';
                    }
                    $done = array_merge($cov['valid'], $cov['handled']);
                    $missing = array_values(array_diff(range(1, max(1, $target)), $done));
                    if ($target === 0) {
                        $missing = [];
                    }
                    if ($excess = array_filter($cov['valid'], fn ($i) => $i > $target)) {
                        $out['conflicts'][] = 'Item #'.$item->id.' (order '.$order->order_number.'): unit(s) '.implode(', ', $excess).' exceed the verified quantity '.$target.'; cancel them from the reservation page.';
                    }
                    if ($missing === []) {
                        $out['already']++;

                        return;
                    }
                    $lapsedIds = array_values(array_intersect_key($cov['lapsed'], array_flip($missing)));
                    $picked = $this->inventory->lockFreeUnits($listing, $period, [$type->id => count($missing)], $lapsedIds)[$type->id];
                    $paid = in_array($category, ['paid', 'partial_refund'], true);
                    $source = $listing->sourceEvent;
                    foreach ($missing as $k => $index) {
                        $unit = $picked[$k];
                        $fields = [
                            'stay_unit_type_id' => $type->id, 'stay_unit_id' => $unit->id, 'stay_period_id' => $period->id,
                            'status' => $paid ? StayReservation::CONFIRMED : StayReservation::HELD,
                            'starts_at' => $period->starts_at, 'ends_at' => $period->ends_at, 'hold_expires_at' => null,
                            'confirmed_at' => $paid ? now() : null,
                        ];
                        if (isset($cov['lapsed'][$index])) {
                            $r = StayReservation::query()->find($cov['lapsed'][$index]);
                            $replaced = ['status' => $r->status, 'unit_type_id' => $r->stay_unit_type_id, 'period_id' => $r->stay_period_id, 'unit_id' => $r->stay_unit_id];
                            $r->forceFill($fields + ['terms_snapshot' => $this->inventory->snapshot($listing, $period, $type) + ['legacy_item_name' => $item->ticket_name]])->save();
                            $action = 'legacy_reacquired';
                        } else {
                            $r = StayReservation::query()->create($fields + [
                                'event_id' => $listing->id, 'order_id' => $item->order_id, 'order_item_id' => $item->id, 'unit_index' => $index,
                                'terms_snapshot' => $this->inventory->snapshot($listing, $period, $type) + ['legacy_item_name' => $item->ticket_name],
                                'price' => $item->ticket_price, 'currency' => 'EGP',
                                'booking_reference' => StayReservation::newReference(), 'voucher_token' => StayReservation::newVoucherToken(),
                                'source' => StayReservation::SOURCE_LEGACY,
                                'legacy_reference' => mb_substr(implode(',', $item->issuedTickets()->pluck('ticket_number')->all()), 0, 255) ?: null,
                                'source_event_ticket_id' => $item->event_ticket_id,
                            ]);
                            $action = 'legacy_imported';
                        }
                        StayActivity::record($action, ['event_id' => $listing->id, 'stay_reservation_id' => $r->id, 'order_id' => $item->order_id,
                            'actor_user_id' => $actor->id, 'to_status' => $r->status, 'properties' => ['order_item_id' => $item->id, 'unit_index' => $index, 'unit' => $unit->code, 'decision_version' => $d->version] + (isset($replaced) ? ['replaced' => $replaced] : [])]);
                        unset($replaced);
                        $out['applied']++;
                    }
                });
            } catch (ValidationException $e) {
                $out['conflicts'][] = 'Item #'.$d->order_item_id.': '.collect($e->errors())->flatten()->first();
            }
        }

        return $out;
    }

    /**
     * Totals of the audit for the review screen and the report: every line and unit of the source counted once, by product state
     * and order category, with entitled, decided and applied units.
     */
    public function auditTotals(Event $listing): array
    {
        $source = $listing->sourceEvent;
        if (! $source) {
            return [];
        }
        $admissionIds = StaySourceMapping::query()->where('event_id', $listing->id)->where('status', 'rejected')->pluck('source_event_ticket_id')->all();
        $all = $this->auditItemsQuery($source)->get(['id', 'event_ticket_id', 'quantity', 'order_id']);
        $admission = $all->filter(fn ($i) => $i->event_ticket_id !== null && in_array((int) $i->event_ticket_id, array_map('intval', $admissionIds), true));
        $rows = $this->legacyItems($listing);

        return [
            'lines' => $all->count(), 'units' => (int) $all->sum('quantity'),
            'admission' => ['lines' => $admission->count(), 'units' => (int) $admission->sum('quantity')],
            'reviewed' => $rows->groupBy('state')->map(fn ($g) => ['lines' => $g->count(), 'units' => (int) $g->sum('quantity')])->all(),
            'by_category' => $rows->groupBy('category')->map(fn ($g) => ['lines' => $g->count(), 'units' => (int) $g->sum('quantity')])->all(),
            'entitled_units' => (int) $rows->where('state', 'stay')->sum(fn ($r) => (int) ($r['entitled'] ?? 0)),
            'unproven_lines' => $rows->filter(fn ($r) => $r['category'] !== 'closed' && $r['entitled'] === null)->count(),
            'import_units' => (int) $rows->sum('target'),
            'applied_units' => (int) $rows->sum('applied'),
            'closed_units' => (int) $rows->where('category', 'closed')->sum('quantity'),
            // open lines with a decision: units not granted (skipped, or a lower reviewed quantity) / open lines not decided yet
            'declined_units' => (int) $rows->filter(fn ($r) => $r['category'] !== 'closed' && $r['decision'] && $r['decision']->decision !== 'pending')->sum(fn ($r) => $r['quantity'] - $r['target']),
            'undecided_units' => (int) $rows->filter(fn ($r) => $r['category'] !== 'closed' && (! $r['decision'] || $r['decision']->decision === 'pending'))->sum('quantity'),
            'foreign_lines' => $rows->filter(fn ($r) => $r['foreign'] !== null)->count(),
            'stale_lines' => $rows->where('stale', true)->count(),
        ];
    }

    /* ================================================================== 3. activation, pause, rollback */

    /**
     * What still prevents the cutover of a linked listing. Computed from the live data every time (and again under lock inside
     * activate()): a product sold or created since the review, a new purchase, a changed payment state or a shortage blocks it.
     */
    public function checklist(Event $listing): array
    {
        $blocking = [];
        $source = $listing->sourceEvent;
        if (! $source) {
            return ['blocking' => ['The source event link is missing.'], 'pending' => 0];
        }
        if ($source->isAccommodation()) {
            $blocking[] = 'The source event is no longer a standard event.';
        }
        foreach ($this->foreignMappings($listing) as $fm) {
            $blocking[] = 'Mapping of product '.$this->ownerText($fm->sourceTicket).', not '.$source->name.': use “Release other-event mappings” before any cutover step.';
        }
        $mappings = StaySourceMapping::query()->where('event_id', $listing->id)->with('sourceTicket')->get()->keyBy('source_event_ticket_id');
        $products = $this->sourceProducts($source);
        $unmapped = $products->reject(fn ($p) => $mappings->has($p['id']));
        if ($unmapped->isNotEmpty()) {
            $blocking[] = $unmapped->count().' product(s) of '.$source->name.' are new since the review ('.$unmapped->map(fn ($p) => '#'.$p['id'].' “'.$p['name'].'”')->implode(', ').'): use “Re-check source”, then classify them.';
        }
        $proposed = $mappings->where('status', 'proposed');
        if ($proposed->isNotEmpty()) {
            $blocking[] = $proposed->count().' product(s) are not classified yet as stay or admission ('.$proposed->map(fn ($m) => '#'.$m->source_event_ticket_id)->implode(', ').').';
        }
        if (! $mappings->contains('status', 'confirmed')) {
            $blocking[] = 'No source product is confirmed as accommodation yet.';
        }
        $drift = $mappings->where('status', 'confirmed')->whereNull('retired_at')->filter(fn ($m) => $m->source_fingerprint !== $this->fingerprint($m->sourceTicket))
            ->reject(fn ($m) => $m->sourceTicket && (int) $m->sourceTicket->event_id !== (int) $source->id);
        if ($drift->isNotEmpty()) {
            $blocking[] = $drift->count().' confirmed source product(s) changed after review ('.$drift->map(fn ($m) => '#'.$m->source_event_ticket_id)->implode(', ').'): check each one and tick “I reviewed the current product”.';
        }

        $items = $this->legacyItems($listing)->filter(fn ($r) => $r['category'] !== 'closed');
        $undecided = $items->filter(fn ($r) => ! $r['decision'] || $r['decision']->decision === 'pending');
        if ($undecided->isNotEmpty()) {
            $blocking[] = $undecided->count().' paid or pending order line(s) have no reviewed decision, including any sold or changed since the last review (items '.$undecided->take(10)->map(fn ($r) => '#'.$r['item']->id)->implode(', ').($undecided->count() > 10 ? ', …' : '').').';
        }
        $stale = $items->where('stale', true);
        if ($stale->isNotEmpty()) {
            $blocking[] = $stale->count().' decision(s) are out of date because the order or line changed after review (items '.$stale->map(fn ($r) => '#'.$r['item']->id)->implode(', ').'): review them again.';
        }
        $wrong = $items->filter(fn ($r) => $r['wrong_terms'] !== []);
        if ($wrong->isNotEmpty()) {
            $blocking[] = $wrong->count().' order line(s) hold stays with different terms than reviewed (items '.$wrong->map(fn ($r) => '#'.$r['item']->id)->implode(', ').'): cancel those stays from the reservation page, then apply again.';
        }
        $unapplied = $items->filter(fn ($r) => ! $r['stale'] && $r['wrong_terms'] === [] && $r['decision']?->decision === 'import' && $r['applied'] < $r['target']);
        if ($unapplied->isNotEmpty()) {
            $blocking[] = $unapplied->count().' reviewed order line(s) do not hold all their units yet (run “Apply reviewed bookings”, or resolve the shortage).';
        }
        $excess = $items->filter(fn ($r) => $r['excess'] !== []);
        if ($excess->isNotEmpty()) {
            $blocking[] = $excess->count().' order line(s) hold more stays than their verified quantity: cancel the extra ones from the reservation page.';
        }
        $conflicts = StayReservation::query()->where('event_id', $listing->id)->where('status', StayReservation::CONFLICT)->count();
        if ($conflicts) {
            $blocking[] = "{$conflicts} paid booking(s) have no unit assigned.";
        }

        return ['blocking' => $blocking, 'pending' => $undecided->count()];
    }

    /**
     * The explicit cutover for THIS listing. Under lock: re-run every check, retire the confirmed mapped offers from NEW sales
     * (kept, not deleted; pending settlements of them still complete), then open the listing. Unrelated products are untouched.
     */
    public function activate(Event $listing, User $actor): array
    {
        return DB::transaction(function () use ($listing, $actor) {
            $listing = Event::query()->lockForUpdate()->findOrFail($listing->id);
            Event::query()->whereKey($listing->source_event_id)->lockForUpdate()->first();
            $mappings = StaySourceMapping::query()->where('event_id', $listing->id)->orderBy('id')->lockForUpdate()->get();
            // Lock the product rows too: a checkout of an old offer either committed before (and is in the review) or waits and is refused.
            $tickets = EventTicket::query()->with('event:id,name')->whereIn('id', $mappings->pluck('source_event_ticket_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            // Ownership is re-checked here, under lock, for every mapping (also already saved ones): nothing changes otherwise.
            $foreign = $mappings->filter(fn ($m) => ($t = $tickets->get($m->source_event_ticket_id)) && (int) $t->event_id !== (int) $listing->source_event_id);
            if ($foreign->isNotEmpty()) {
                throw ValidationException::withMessages(['activation' => $foreign->map(fn ($m) => 'Product '.$this->ownerText($tickets->get($m->source_event_ticket_id))
                    .', not the source event: release that mapping first. Nothing was changed.')->values()->all()]);
            }
            $mappings = $mappings->where('status', 'confirmed');

            $ready = $this->setup->readiness($listing);
            if ($ready['blocking'] !== []) {
                throw ValidationException::withMessages(['activation' => $ready['blocking']]);
            }

            $retired = [];
            foreach ($mappings as $m) {
                if ($m->retired_at) {
                    continue;
                }
                $ticket = $tickets->get($m->source_event_ticket_id);
                $m->forceFill(['retired_at' => now(), 'status_before_retire' => $ticket?->status])->save();
                if ($ticket && $ticket->status === 'active') {
                    $ticket->forceFill(['status' => 'inactive'])->save();
                }
                if ($ticket) { // our own retirement is not "drift"
                    $m->forceFill(['source_fingerprint' => $this->fingerprint($ticket)])->save();
                }
                $retired[] = $m->source_event_ticket_id;
            }
            $listing->forceFill(['status' => 'active', 'stay_sales_paused_at' => null])->save();
            StayActivity::record('cutover_activated', ['event_id' => $listing->id, 'actor_user_id' => $actor->id, 'properties' => ['retired_ticket_ids' => $retired]]);

            return ['retired' => $retired];
        });
    }

    /**
     * Confirmed mapped old products that could sell right now (not retired, or re-enabled). Locks the source event and those
     * ticket rows in the order checkout uses, so the answer stays true until the caller's transaction ends.
     *
     * @return list<int> source ticket ids
     */
    public function lockAndListSellableLegacyOffers(Event $listing, bool $lock = true): array
    {
        if (! $listing->source_event_id) {
            return [];
        }
        Event::query()->whereKey($listing->source_event_id)->when($lock, fn ($q) => $q->lockForUpdate())->first();
        $mappings = StaySourceMapping::query()->where('event_id', $listing->id)->where('status', 'confirmed')->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get();
        $tickets = EventTicket::query()->whereIn('id', $mappings->pluck('source_event_ticket_id'))->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get()->keyBy('id');

        return $mappings->filter(fn ($m) => ! ($t = $tickets->get($m->source_event_ticket_id)) || (int) $t->event_id === (int) $listing->source_event_id)
            ->filter(fn ($m) => $m->retired_at === null || $tickets->get($m->source_event_ticket_id)?->status === 'active')
            ->pluck('source_event_ticket_id')->map(fn ($id) => (int) $id)->values()->all();
    }

    /**
     * Rollback: ALWAYS pauses new stay sales first (never blocked), then, only when asked and only when it is safe, gives the
     * old offers back. The old products have no stock limit, so they can only be restored while the stay inventory has nothing
     * to protect: no held, confirmed or checked-in stay, no paid booking waiting for a unit, and no order with a stay still
     * awaiting payment (any channel). Otherwise they stay closed and the reason is returned. Never deletes stay data and never
     * opens both channels: a restored listing can only reopen through a fresh activation.
     *
     * @return array{paused: bool, restored: list<int>, restore_refused: ?string, kept_confirmed: int}
     */
    public function rollback(Event $listing, User $actor, bool $reopenLegacyOffers): array
    {
        return DB::transaction(function () use ($listing, $actor, $reopenLegacyOffers) {
            // Same lock new-channel checkouts take on the listing: nothing new is placed while this runs.
            $listing = Event::query()->lockForUpdate()->findOrFail($listing->id);
            if (! $listing->stay_sales_paused_at) {
                $listing->forceFill(['stay_sales_paused_at' => now()])->save();
            }
            $out = ['paused' => true, 'restored' => [], 'restore_refused' => null, 'kept_confirmed' => StayReservation::query()->where('event_id', $listing->id)
                ->whereIn('status', StayReservation::COMMITTED)->count()];

            if ($reopenLegacyOffers) {
                $now = now();
                $protected = StayReservation::query()->where('event_id', $listing->id)->where('ends_at', '>', $now)
                    ->where(fn ($q) => $q->whereIn('status', [StayReservation::CONFIRMED, StayReservation::CHECKED_IN, StayReservation::CONFLICT])
                        ->orWhere(fn ($h) => $h->where('status', StayReservation::HELD)->where(fn ($e) => $e->whereNull('hold_expires_at')->orWhere('hold_expires_at', '>', $now))))
                    ->count();
                $awaitingPayment = Order::query()->whereIn('status', self::PENDING)
                    ->whereIn('id', StayReservation::query()->where('event_id', $listing->id)->select('order_id'))->count();
                Event::query()->whereKey($listing->source_event_id)->lockForUpdate()->first();
                $foreign = $this->foreignMappings($listing, lock: true);
                if ($foreign->isNotEmpty()) {
                    $out['restore_refused'] = 'The old products were NOT reopened: '.$foreign->map(fn ($m) => 'a mapping points at product '.$this->ownerText($m->sourceTicket))->implode('; ')
                        .'. Release other-event mappings first. The listing is paused; nothing else changed.';
                } elseif ($protected > 0 || $awaitingPayment > 0) {
                    $out['restore_refused'] = 'The old products were NOT reopened: they have no stock limit, so they could sell units that are already '
                        .'booked ('.$protected.' current or future stay(s), paid conflicts included) or still being paid for ('.$awaitingPayment.' order(s)). '
                        .'The listing is paused; bookings, vouchers and staff access are unchanged.';
                } else {
                    foreach (StaySourceMapping::query()->where('event_id', $listing->id)->whereNotNull('retired_at')->orderBy('id')->lockForUpdate()->get() as $m) {
                        $ticket = EventTicket::query()->lockForUpdate()->find($m->source_event_ticket_id);
                        if ($ticket && (int) $ticket->event_id !== (int) $listing->source_event_id) {
                            continue; // never reached (refused above); defensive: another event's product is never restored from here
                        }
                        if ($ticket && $ticket->status === 'inactive' && $m->status_before_retire === 'active') {
                            $ticket->forceFill(['status' => 'active'])->save();
                        }
                        $m->forceFill(['retired_at' => null] + ($ticket ? ['source_fingerprint' => $this->fingerprint($ticket)] : []))->save();
                        $out['restored'][] = $m->source_event_ticket_id;
                    }
                }
            }
            StayActivity::record('cutover_rollback', ['event_id' => $listing->id, 'actor_user_id' => $actor->id, 'properties' => $out]);

            return $out;
        });
    }

    /** Non-sensitive reconciliation report (counts + ids only). */
    public function report(Event $listing): array
    {
        return [
            'listing' => ['id' => $listing->id, 'slug' => $listing->slug, 'status' => $listing->status, 'paused' => (bool) $listing->stay_sales_paused_at],
            'source_event_id' => $listing->source_event_id,
            'mappings' => StaySourceMapping::query()->where('event_id', $listing->id)->get()->map(fn ($m) => [
                'id' => $m->id, 'source_ticket_id' => $m->source_event_ticket_id, 'status' => $m->status, 'unit_type_id' => $m->stay_unit_type_id,
                'period_id' => $m->stay_period_id, 'version' => $m->version, 'retired' => (bool) $m->retired_at])->all(),
            'audit' => $this->auditTotals($listing),
            'checklist' => $this->checklist($listing)['blocking'],
            'changed' => $this->drift($listing),
        ];
    }
}
