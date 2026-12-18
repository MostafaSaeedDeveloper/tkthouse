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

    /** Linked items (by id) plus older unlinked items whose exact snapshot text names this product (evidence only). */
    private function itemsFor(Event $source, EventTicket $ticket)
    {
        return OrderItem::query()->with(['order' => fn ($q) => $q->withTrashed()])
            ->where(fn ($q) => $q->where('event_ticket_id', $ticket->id)
                ->orWhere(fn ($w) => $w->whereNull('event_ticket_id')->where('event_id', $source->id)
                    ->whereIn('ticket_name', [$source->name.' - '.$ticket->name, $ticket->name])));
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
            foreach ($candidates as $c) {
                $exists = $existing && StaySourceMapping::query()->where('event_id', $existing->id)->where('source_event_ticket_id', $c['ticket']->id)->exists();
                $report[$exists ? 'reused' : 'created'][] = 'mapping #'.$c['ticket']->id.' → '.(self::LABELS[$c['suggested_key']] ?? $c['suggested_key']).' (proposed)';
            }
            if ($existing) {
                $report['changed'] = $this->drift($existing);
            }

            return $this->totals($report);
        }

        if ($candidates->isEmpty()) {
            return $this->totals($report);
        }

        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                DB::transaction(function () use ($source, $candidates, $byKey, $setupKey, $actor, &$report) {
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

                    foreach ($candidates as $c) {
                        $t = $c['ticket'];
                        $mapping = StaySourceMapping::query()->where('event_id', $listing->id)->where('source_event_ticket_id', $t->id)->first();
                        if ($mapping) {
                            $report['reused'][] = 'mapping #'.$t->id.' ('.$mapping->status.')';
                            if ($mapping->source_fingerprint !== $this->fingerprint($t)) {
                                $report['changed'][] = 'source product #'.$t->id.' changed since it was mapped (now “'.$t->name.'”, '.number_format((float) $t->price, 2).' EGP, '.$t->status.'): review proposed.';
                            }

                            continue;
                        }
                        $type = StayUnitType::query()->where('event_id', $listing->id)->where('key', $c['suggested_key'])->first();
                        StaySourceMapping::query()->create([
                            'event_id' => $listing->id, 'source_event_id' => $source->id, 'source_event_ticket_id' => $t->id,
                            'stay_unit_type_id' => $type?->id, 'stay_period_id' => null, 'status' => 'proposed',
                            'snapshot' => $this->ticketSnapshot($t) + ['evidence' => $c['evidence']], 'source_fingerprint' => $this->fingerprint($t),
                        ]);
                        $report['created'][] = 'mapping #'.$t->id.' “'.$t->name.'” → '.($type?->name ?? '?').' (proposed; which stay it granted is unknown until reviewed)';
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

    private function fingerprint(EventTicket $t): string
    {
        return hash('sha256', json_encode([$t->name, (string) $t->price, $t->status, $t->max_per_order, $t->discount_type, (string) $t->discount_value]));
    }

    /** Proposed changes: source products that drifted since they were mapped (never applied automatically). */
    public function drift(Event $listing): array
    {
        return StaySourceMapping::query()->where('event_id', $listing->id)->with('sourceTicket')->get()
            ->filter(fn ($m) => ! $m->sourceTicket || $m->source_fingerprint !== $this->fingerprint($m->sourceTicket))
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

    /** Confirms (or rejects / edits) mappings. $rows[mapping_id] = [status, stay_unit_type_id, stay_period_id]. */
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
                $status = in_array($row['status'] ?? '', ['proposed', 'confirmed', 'rejected'], true) ? $row['status'] : $m->status;
                $typeId = isset($row['stay_unit_type_id']) && $row['stay_unit_type_id'] !== '' ? (int) $row['stay_unit_type_id'] : null;
                $periodId = isset($row['stay_period_id']) && $row['stay_period_id'] !== '' ? (int) $row['stay_period_id'] : null;
                if ($typeId && ! StayUnitType::query()->where('event_id', $listing->id)->whereKey($typeId)->exists()) {
                    throw ValidationException::withMessages(['mappings' => 'Unit type of another listing.']);
                }
                if ($periodId && ! StayPeriod::query()->where('event_id', $listing->id)->whereKey($periodId)->exists()) {
                    throw ValidationException::withMessages(['mappings' => 'Period of another listing.']);
                }
                if ($status === 'confirmed' && ! $typeId) {
                    throw ValidationException::withMessages(['mappings' => 'Choose the unit type before confirming product #'.$m->source_event_ticket_id.'.']);
                }
                $ticket = EventTicket::query()->find($m->source_event_ticket_id);
                $m->fill(['status' => $status, 'stay_unit_type_id' => $typeId, 'stay_period_id' => $periodId]);
                if ($m->isDirty()) {
                    $m->forceFill([
                        'version' => $m->version + 1,
                        'confirmed_by' => $status === 'confirmed' ? $actor->id : null,
                        'confirmed_at' => $status === 'confirmed' ? now() : null,
                        // confirming accepts the source as it is now (drift acknowledged)
                        'source_fingerprint' => $status === 'confirmed' && $ticket ? $this->fingerprint($ticket) : $m->source_fingerprint,
                    ])->save();
                    StayActivity::record('mapping_'.$status, ['event_id' => $listing->id, 'actor_user_id' => $actor->id,
                        'properties' => ['mapping_id' => $m->id, 'source_event_ticket_id' => $m->source_event_ticket_id, 'unit_type_id' => $typeId, 'period_id' => $periodId, 'version' => $m->version]]);
                }
            }
        });
    }

    /** Bulk-confirms every PROPOSED mapping that already has a unit type (one reviewed confirmation). */
    public function confirmProposed(Event $listing, User $actor): int
    {
        $rows = StaySourceMapping::query()->where('event_id', $listing->id)->where('status', 'proposed')->whereNotNull('stay_unit_type_id')
            ->get()->mapWithKeys(fn ($m) => [$m->id => ['status' => 'confirmed', 'stay_unit_type_id' => $m->stay_unit_type_id, 'stay_period_id' => $m->stay_period_id]])->all();
        $this->saveMappings($listing, $rows, $actor);

        return count($rows);
    }

    /**
     * Every order item that may carry stay rights, per mapped product, with the recorded decision and what was applied.
     * Linked by event_ticket_id; unlinked text matches are listed for review but never acted on without a decision.
     */
    public function legacyItems(Event $listing): Collection
    {
        $source = $listing->sourceEvent;
        if (! $source) {
            return collect();
        }
        $mappings = StaySourceMapping::query()->where('event_id', $listing->id)->with(['sourceTicket', 'period', 'unitType'])->get();
        $decisions = StayLegacyDecision::query()->where('event_id', $listing->id)->get()->keyBy('order_item_id');

        return $mappings->flatMap(function (StaySourceMapping $m) use ($source, $decisions) {
            if (! $m->sourceTicket) {
                return [];
            }

            return $this->itemsFor($source, $m->sourceTicket)->with('issuedTickets')->orderBy('id')->get()
                ->map(function (OrderItem $item) use ($m, $decisions) {
                    $order = $item->order;
                    $status = $order?->trashed() ? 'deleted' : ($order?->status ?? 'missing');
                    $applied = StayReservation::query()->where('order_item_id', $item->id)->count();
                    $decision = $decisions->get($item->id);
                    $category = match (true) {
                        $status === 'partially_refunded' => 'partial_refund',
                        in_array($status, self::PAID, true) => 'paid',
                        in_array($status, self::PENDING, true) => 'pending',
                        default => 'closed',
                    };

                    return [
                        'item' => $item, 'order' => $order, 'mapping' => $m, 'status' => $status, 'category' => $category,
                        'linked' => (int) $item->event_ticket_id === (int) $m->source_event_ticket_id,
                        'quantity' => (int) $item->quantity, 'applied' => $applied, 'decision' => $decision,
                        'period_id' => $decision?->stay_period_id ?? $m->stay_period_id,
                        'tickets' => $item->issuedTickets->pluck('ticket_number')->all(),
                        // A default PROPOSAL for the bulk confirmation; nothing is granted until it is saved as a decision.
                        'proposed' => match (true) {
                            ! ((int) $item->event_ticket_id === (int) $m->source_event_ticket_id) => 'review', // text-only evidence
                            $m->status !== 'confirmed' => 'review',
                            $category === 'closed' => 'skip',
                            $category === 'partial_refund' => 'review',
                            ($decision?->stay_period_id ?? $m->stay_period_id) === null => 'review',
                            default => 'import',
                        },
                    ];
                });
        })->values();
    }

    /** Records reviewed decisions. $rows[order_item_id] = [decision: import|skip|pending, stay_period_id?, notes?]. */
    public function saveDecisions(Event $listing, array $rows, User $actor): int
    {
        $eligible = $this->legacyItems($listing)->keyBy(fn ($r) => $r['item']->id);
        $n = 0;
        DB::transaction(function () use ($listing, $rows, $actor, $eligible, &$n) {
            foreach ($rows as $itemId => $row) {
                $entry = $eligible->get((int) $itemId);
                if (! $entry) {
                    throw ValidationException::withMessages(['decisions' => 'Order item #'.$itemId.' is not a candidate of this listing.']);
                }
                $decision = in_array($row['decision'] ?? '', ['import', 'skip', 'pending'], true) ? $row['decision'] : 'pending';
                $periodId = isset($row['stay_period_id']) && $row['stay_period_id'] !== '' ? (int) $row['stay_period_id'] : $entry['period_id'];
                if ($periodId && ! StayPeriod::query()->where('event_id', $listing->id)->whereKey($periodId)->exists()) {
                    throw ValidationException::withMessages(['decisions' => 'Period of another listing.']);
                }
                if ($decision === 'import' && (! $periodId || $entry['mapping']->status !== 'confirmed' || in_array($entry['category'], ['closed'], true))) {
                    throw ValidationException::withMessages(['decisions' => 'Item #'.$itemId.' cannot be imported: confirm its product mapping and choose the stay it bought (closed orders are never imported).']);
                }
                $existing = StayLegacyDecision::query()->where('event_id', $listing->id)->where('order_item_id', (int) $itemId)->lockForUpdate()->first();
                if ($existing && $entry['applied'] > 0 && ($existing->decision !== $decision || (int) $existing->stay_period_id !== (int) $periodId)) {
                    throw ValidationException::withMessages(['decisions' => 'Item #'.$itemId.' was already applied; change its reservations from the bookings view instead.']);
                }
                StayLegacyDecision::query()->updateOrCreate(['event_id' => $listing->id, 'order_item_id' => (int) $itemId], [
                    'decision' => $decision, 'stay_period_id' => $periodId, 'notes' => mb_substr((string) ($row['notes'] ?? $existing?->notes ?? ''), 0, 1000) ?: null,
                    'decided_by' => $actor->id, 'decided_at' => now(),
                ]);
                $n++;
            }
            StayActivity::record('legacy_decisions_saved', ['event_id' => $listing->id, 'actor_user_id' => $actor->id, 'properties' => ['count' => $n]]);
        });

        return $n;
    }

    /** Saves the default proposal of every still-undecided item whose proposal is import or skip (one bulk confirmation). */
    public function acceptProposals(Event $listing, User $actor): int
    {
        $rows = $this->legacyItems($listing)->filter(fn ($r) => ! $r['decision'] && in_array($r['proposed'], ['import', 'skip'], true))
            ->mapWithKeys(fn ($r) => [$r['item']->id => ['decision' => $r['proposed'], 'stay_period_id' => $r['period_id']]])->all();

        return $rows ? $this->saveDecisions($listing, $rows, $actor) : 0;
    }

    /**
     * Attaches reservations to the ORIGINAL order items for every "import" decision, once per (item, unit index). Paid lines
     * become confirmed stays; pending lines hold their units until the order settles or closes. Units are allocated from real
     * inventory under the unit lock; a shortage leaves the item unapplied (reported, blocks activation). Nothing about the
     * order, its payment, tickets, QR codes, PDFs or messages changes, and no order-paid hook is replayed.
     *
     * @return array{applied: int, already: int, conflicts: list<string>, skipped: int}
     */
    public function applyLegacy(Event $listing, User $actor): array
    {
        $out = ['applied' => 0, 'already' => 0, 'conflicts' => [], 'skipped' => 0];
        foreach ($this->legacyItems($listing) as $row) {
            $d = $row['decision'];
            if (! $d || $d->decision !== 'import') {
                $out['skipped']++;

                continue;
            }
            if ($row['applied'] >= $row['quantity']) {
                $out['already']++;

                continue;
            }
            if (! in_array($row['category'], ['paid', 'pending', 'partial_refund'], true)) {
                $out['conflicts'][] = 'Item #'.$row['item']->id.' is now '.$row['status'].' and was not imported.';

                continue;
            }
            $period = StayPeriod::query()->where('event_id', $listing->id)->find($d->stay_period_id);
            $type = $row['mapping']->unitType;
            if (! $period || ! $period->hasTimes() || ! $type) {
                $out['conflicts'][] = 'Item #'.$row['item']->id.': its stay period needs confirmed dates and times first.';

                continue;
            }

            try {
                DB::transaction(function () use ($listing, $row, $period, $type, $actor, &$out) {
                    $item = $row['item'];
                    $have = StayReservation::query()->where('order_item_id', $item->id)->lockForUpdate()->pluck('unit_index')->all();
                    $missing = array_values(array_diff(range(1, $row['quantity']), $have));
                    $picked = $this->inventory->lockFreeUnits($listing, $period, [$type->id => count($missing)])[$type->id];
                    $paid = in_array($row['category'], ['paid', 'partial_refund'], true);
                    foreach ($missing as $k => $index) {
                        $unit = $picked[$k];
                        $r = StayReservation::query()->create([
                            'event_id' => $listing->id, 'order_id' => $item->order_id, 'order_item_id' => $item->id, 'unit_index' => $index,
                            'stay_unit_type_id' => $type->id, 'stay_unit_id' => $unit->id, 'stay_period_id' => $period->id,
                            'status' => $paid ? StayReservation::CONFIRMED : StayReservation::HELD,
                            'starts_at' => $period->starts_at, 'ends_at' => $period->ends_at,
                            'terms_snapshot' => $this->inventory->snapshot($listing, $period, $type) + ['legacy_item_name' => $item->ticket_name],
                            'price' => $item->ticket_price, 'currency' => 'EGP',
                            'hold_expires_at' => null, // a pending legacy line holds until its order is paid or closes
                            'confirmed_at' => $paid ? now() : null,
                            'booking_reference' => StayReservation::newReference(), 'voucher_token' => StayReservation::newVoucherToken(),
                            'source' => StayReservation::SOURCE_LEGACY,
                            'legacy_reference' => mb_substr(implode(',', $row['tickets']), 0, 255) ?: null,
                            'source_event_ticket_id' => $row['mapping']->source_event_ticket_id,
                        ]);
                        StayActivity::record('legacy_imported', ['event_id' => $listing->id, 'stay_reservation_id' => $r->id, 'order_id' => $item->order_id,
                            'actor_user_id' => $actor->id, 'to_status' => $r->status, 'properties' => ['order_item_id' => $item->id, 'unit' => $unit->code, 'original_tickets' => $row['tickets']]]);
                        $out['applied']++;
                    }
                });
            } catch (ValidationException $e) {
                $out['conflicts'][] = 'Item #'.$row['item']->id.' (order '.$row['order']?->order_number.'): '.collect($e->errors())->flatten()->first();
            }
        }

        return $out;
    }

    /* ================================================================== 3. activation, pause, rollback */

    /** What still prevents the cutover of a linked listing (cutover-specific part of the readiness checklist). */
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
        $mappings = StaySourceMapping::query()->where('event_id', $listing->id)->get();
        if ($mappings->isEmpty()) {
            $blocking[] = 'No source products are mapped yet.';
        }
        if (($proposed = $mappings->where('status', 'proposed')->count()) > 0) {
            $blocking[] = "{$proposed} source product mapping(s) still need confirmation or rejection.";
        }
        $confirmedDrift = StaySourceMapping::query()->where('event_id', $listing->id)->where('status', 'confirmed')->whereNull('retired_at')->with('sourceTicket')->get()
            ->filter(fn ($m) => ! $m->sourceTicket || $m->source_fingerprint !== $this->fingerprint($m->sourceTicket))->count();
        if ($confirmedDrift) {
            $blocking[] = "{$confirmedDrift} confirmed source product(s) changed after review: re-confirm them.";
        }

        $items = $this->legacyItems($listing)->filter(fn ($r) => $r['mapping']->status !== 'rejected');
        $undecided = $items->filter(fn ($r) => $r['category'] !== 'closed' && (! $r['decision'] || $r['decision']->decision === 'pending'));
        if ($undecided->isNotEmpty()) {
            $blocking[] = $undecided->count().' paid or pending order line(s) have no reviewed decision (including any sold since the last review).';
        }
        $unapplied = $items->filter(fn ($r) => $r['decision']?->decision === 'import' && $r['applied'] < $r['quantity'] && $r['category'] !== 'closed');
        if ($unapplied->isNotEmpty()) {
            $blocking[] = $unapplied->count().' reviewed order line(s) are not applied to inventory yet (run “Apply reviewed bookings”, or resolve the shortage).';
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
            $mappings = StaySourceMapping::query()->where('event_id', $listing->id)->where('status', 'confirmed')->lockForUpdate()->get();
            // Lock the source ticket rows too: a checkout of an old offer either committed before (and is in the review) or waits and is refused.
            EventTicket::query()->whereIn('id', $mappings->pluck('source_event_ticket_id'))->orderBy('id')->lockForUpdate()->get();

            $ready = $this->setup->readiness($listing);
            if ($ready['blocking'] !== []) {
                throw ValidationException::withMessages(['activation' => $ready['blocking']]);
            }

            $retired = [];
            foreach ($mappings as $m) {
                if ($m->retired_at) {
                    continue;
                }
                $ticket = EventTicket::query()->find($m->source_event_ticket_id);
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
     * Rollback: pause new stay sales and (optionally) give the old offers back. Never deletes stay data and never re-opens both
     * channels: the old offers return only while the listing is paused and no new-channel hold is outstanding.
     */
    public function rollback(Event $listing, User $actor, bool $reopenLegacyOffers): array
    {
        return DB::transaction(function () use ($listing, $actor, $reopenLegacyOffers) {
            $listing = Event::query()->lockForUpdate()->findOrFail($listing->id);
            if (! $listing->stay_sales_paused_at) {
                $listing->forceFill(['stay_sales_paused_at' => now()])->save();
            }
            $out = ['paused' => true, 'restored' => [], 'kept_confirmed' => StayReservation::query()->where('event_id', $listing->id)
                ->where('source', StayReservation::SOURCE_CHECKOUT)->whereIn('status', StayReservation::COMMITTED)->count()];
            if ($reopenLegacyOffers) {
                $openHolds = StayReservation::query()->where('event_id', $listing->id)->where('source', StayReservation::SOURCE_CHECKOUT)
                    ->where('status', StayReservation::HELD)->where(fn ($q) => $q->whereNull('hold_expires_at')->orWhere('hold_expires_at', '>', now()))->count();
                if ($openHolds > 0) {
                    throw ValidationException::withMessages(['rollback' => "{$openHolds} new-channel checkout(s) still hold units. Wait for them to settle or expire, then retry."]);
                }
                foreach (StaySourceMapping::query()->where('event_id', $listing->id)->whereNotNull('retired_at')->lockForUpdate()->get() as $m) {
                    $ticket = EventTicket::query()->lockForUpdate()->find($m->source_event_ticket_id);
                    if ($ticket && $ticket->status === 'inactive' && $m->status_before_retire === 'active') {
                        $ticket->forceFill(['status' => 'active'])->save();
                    }
                    $m->forceFill(['retired_at' => null] + ($ticket ? ['source_fingerprint' => $this->fingerprint($ticket)] : []))->save();
                    $out['restored'][] = $m->source_event_ticket_id;
                }
            }
            StayActivity::record('cutover_rollback', ['event_id' => $listing->id, 'actor_user_id' => $actor->id, 'properties' => $out]);

            return $out;
        });
    }

    /** Non-sensitive reconciliation report (counts + ids only). */
    public function report(Event $listing): array
    {
        $items = $this->legacyItems($listing);

        return [
            'listing' => ['id' => $listing->id, 'slug' => $listing->slug, 'status' => $listing->status, 'paused' => (bool) $listing->stay_sales_paused_at],
            'source_event_id' => $listing->source_event_id,
            'mappings' => StaySourceMapping::query()->where('event_id', $listing->id)->get()->map(fn ($m) => [
                'id' => $m->id, 'source_ticket_id' => $m->source_event_ticket_id, 'status' => $m->status, 'unit_type_id' => $m->stay_unit_type_id,
                'period_id' => $m->stay_period_id, 'version' => $m->version, 'retired' => (bool) $m->retired_at])->all(),
            'legacy' => [
                'lines' => $items->count(),
                'units' => $items->sum('quantity'),
                'by_category' => $items->groupBy('category')->map(fn ($r) => ['lines' => $r->count(), 'units' => $r->sum('quantity')])->all(),
                'decided' => $items->filter(fn ($r) => $r['decision'] && $r['decision']->decision !== 'pending')->count(),
                'applied_units' => $items->sum('applied'),
                'text_only_lines' => $items->where('linked', false)->count(),
            ],
            'checklist' => $this->checklist($listing)['blocking'],
            'changed' => $this->drift($listing),
        ];
    }
}
