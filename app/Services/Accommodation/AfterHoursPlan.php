<?php

namespace App\Services\Accommodation;

use App\Models\AccommodationPeriod;
use App\Models\AccommodationRate;
use App\Models\Event;
use App\Models\EventTicket;
use App\Models\OrderItem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;

/**
 * Prepares the existing After Hours event (id 38) for accommodation IN PLACE. Read-only inspect() powers the dry run; apply() is used
 * by AfterHoursAccommodationSeeder only.
 *
 * Identity is proven by stable identifiers (event id + slug + dates + venue; ticket ids + their event id), never by ticket names, which
 * may contain encoding differences. Nothing here creates an event or a ticket, touches orders, payments, issued tickets, QR codes or
 * the scanner, sends notifications, or invents prices, unit counts or stay times: those are left for an administrator to confirm in
 * the event editor, and incomplete accommodation stays unavailable to the stay selector (which itself stays off until switched on).
 */
final class AfterHoursPlan
{
    public const EVENT_ID = 38;
    public const SLUG = 'after-hours';
    public const NAME = 'After Hours';
    public const VENUE = 'Forgotten Island';
    public const START = '2026-12-31';
    public const END = '2027-01-02';

    /** @var list<int> */
    public const ADMISSION_IDS = [2725, 2726, 2727, 2731, 2732, 2733];

    /** @var array<int, array{0: int, 1: int}> ticket id => [minimum guests, maximum guests] */
    public const ACCOMMODATION = [2728 => [2, 3], 2729 => [2, 2], 2730 => [3, 4]];

    /** Stay dates only; the times are confirmed by an administrator. */
    public const PERIODS = [
        ['name' => 'Night 1', 'in' => '2026-12-31', 'out' => '2027-01-01'],
        ['name' => 'Night 2', 'in' => '2027-01-01', 'out' => '2027-01-02'],
        ['name' => 'Full Stay', 'in' => '2026-12-31', 'out' => '2027-01-02'],
    ];

    public const MARKER = 'After Hours accommodation prepared';

    public function __construct(private readonly AccommodationInventory $inventory)
    {
    }

    /** Everything the preview reports. Performs no writes. */
    public function inspect(): array
    {
        $report = ['blocking' => [], 'event' => null, 'products' => [], 'sales' => [], 'commitments' => [], 'ambiguous' => [], 'changes' => [], 'missing' => [], 'already_prepared' => false];

        $event = Event::query()->find(self::EVENT_ID);
        if (! $event) {
            $report['blocking'][] = 'Event #'.self::EVENT_ID.' does not exist.';

            return $report;
        }

        $report['event'] = [
            'id' => $event->id, 'name' => $event->name, 'slug' => $event->slug, 'location' => $event->location,
            'start' => $event->event_date?->toDateString(), 'end' => $event->end_date?->toDateString(), 'status' => $event->status,
            'event_type' => $event->event_type, 'selector_enabled' => (bool) $event->accommodation_selector_enabled,
        ];
        foreach ($this->identityProblems($event) as $problem) {
            $report['blocking'][] = $problem;
        }

        $expected = array_merge(self::ADMISSION_IDS, array_keys(self::ACCOMMODATION));
        $tickets = EventTicket::query()->whereIn('id', $expected)->get()->keyBy('id');
        foreach ($expected as $id) {
            $t = $tickets->get($id);
            if (! $t) {
                $report['blocking'][] = "Ticket #{$id} does not exist.";
                continue;
            }
            if ((int) $t->event_id !== self::EVENT_ID) {
                $report['blocking'][] = "Ticket #{$id} belongs to event #{$t->event_id}, not #".self::EVENT_ID.': it will not be modified.';
            }
        }
        $others = EventTicket::query()->where('event_id', self::EVENT_ID)->whereNotIn('id', $expected)->get();
        foreach ($others as $t) {
            $report['ambiguous'][] = "Ticket #{$t->id} (".$this->safe($t->name).') is on the event but not in the verified list: left unchanged.';
        }

        foreach ($expected as $id) {
            $t = $tickets->get($id);
            if (! $t) {
                continue;
            }
            $proposed = isset(self::ACCOMMODATION[$id]) ? EventTicket::ACCOMMODATION : EventTicket::ADMISSION;
            $report['products'][] = [
                'id' => $id, 'name' => $this->safe($t->name), 'event_id' => (int) $t->event_id, 'price' => (float) $t->price,
                'max_per_order' => (int) $t->max_per_order, 'status' => $t->status, 'category' => $t->ticket_category, 'proposed' => $proposed,
                'guests' => isset(self::ACCOMMODATION[$id]) ? self::ACCOMMODATION[$id][0].'–'.self::ACCOMMODATION[$id][1] : null,
            ];
            $report['sales'][$id] = $this->sales($event, $t);
        }

        foreach (array_keys(self::ACCOMMODATION) as $id) {
            if (! ($t = $tickets->get($id)) || (int) $t->event_id !== self::EVENT_ID) {
                continue;
            }
            $withStay = OrderItem::query()->where('event_ticket_id', $id)->whereNotNull('accommodation_period_id')->count();
            $legacy = $this->inventory->legacyUnits($t);
            $report['commitments'][$id] = ['live_without_stay' => $legacy, 'items_with_stay' => $withStay];
            if ($legacy > 0) {
                $report['ambiguous'][] = "Ticket #{$id}: {$legacy} live ".($legacy === 1 ? 'unit was' : 'units were').' sold before stays existed; the stay cannot be proven. The editor asks how they count (until then they occupy every stay).';
            }
        }

        // Items of this event without a ticket link: their product can't be proven from text alone.
        $unlinked = OrderItem::query()->where('event_id', self::EVENT_ID)->whereNull('event_ticket_id')->count();
        if ($unlinked > 0) {
            $report['ambiguous'][] = "{$unlinked} order ".($unlinked === 1 ? 'item has' : 'items have').' no ticket link (older sales). They are left as they are; any that exactly match an accommodation ticket name are counted conservatively.';
        }
        // Items linked to these tickets but recorded under another event id.
        $crossed = OrderItem::query()->whereIn('event_ticket_id', $expected)->where(fn ($q) => $q->whereNull('event_id')->orWhere('event_id', '!=', self::EVENT_ID))->count();
        if ($crossed > 0) {
            $report['ambiguous'][] = "{$crossed} order ".($crossed === 1 ? 'item is' : 'items are').' linked to these tickets but recorded under another event: left unchanged.';
        }

        $report['already_prepared'] = $this->prepared($event);
        $report['changes'] = $this->changes($event, $tickets);
        $report['missing'] = $this->missing($event, $tickets);

        return $report;
    }

    /**
     * Applies the plan in one transaction. Idempotent: the first run prepares; later runs only fill what is still empty and never
     * overwrite an administrator's edits (category, guests, stays, prices, quantities, selector switch).
     *
     * @return array{applied: list<string>, report: array}
     */
    public function apply(): array
    {
        return DB::transaction(function () {
            Event::query()->whereKey(self::EVENT_ID)->lockForUpdate()->first();
            $report = $this->inspect();
            if ($report['blocking']) {
                throw new \RuntimeException("After Hours could not be verified; nothing was changed:\n - ".implode("\n - ", $report['blocking']));
            }

            $event = Event::query()->findOrFail(self::EVENT_ID);
            $firstRun = ! $this->prepared($event);
            $applied = [];
            $eventsBefore = Event::query()->count();
            $ticketsBefore = EventTicket::query()->count();

            if ($firstRun && $event->event_type !== Event::TYPE_ACCOMMODATION) {
                $event->forceFill(['event_type' => Event::TYPE_ACCOMMODATION])->saveQuietly();
                $applied[] = 'Event type set to accommodation (id, slug, URL, status, media and content unchanged).';
            }

            $locked = EventTicket::query()->where('event_id', self::EVENT_ID)->whereIn('id', array_keys(self::ACCOMMODATION))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach (self::ACCOMMODATION as $id => [$min, $max]) {
                $t = $locked->get($id);
                $changes = [];
                if ($firstRun && $t->ticket_category !== EventTicket::ACCOMMODATION) {
                    $changes['ticket_category'] = EventTicket::ACCOMMODATION;
                }
                if ($t->minimum_guests === null) {
                    $changes['minimum_guests'] = $min;
                }
                if ($t->maximum_guests === null) {
                    $changes['maximum_guests'] = $max;
                }
                if ($changes) {
                    // Only these columns: price, discount, limits, status and name are never touched.
                    EventTicket::query()->whereKey($id)->update($changes + ['updated_at' => now()]);
                    $applied[] = "Ticket #{$id}: ".implode(', ', array_map(fn ($k, $v) => "{$k} = {$v}", array_keys($changes), $changes)).'.';
                }
            }

            if ($firstRun && ! AccommodationPeriod::query()->where('event_id', self::EVENT_ID)->exists()) {
                foreach (self::PERIODS as $i => $p) {
                    $period = AccommodationPeriod::create([
                        'event_id' => self::EVENT_ID, 'name' => $p['name'],
                        'check_in_at' => Carbon::parse($p['in'].' 00:00', config('app.timezone')),
                        'check_out_at' => Carbon::parse($p['out'].' 00:00', config('app.timezone')),
                        'is_active' => true, 'needs_confirmation' => true, 'sort_order' => $i,
                    ]);
                    foreach (array_keys(self::ACCOMMODATION) as $ticketId) {
                        // A row per ticket and stay, switched off and without a price: the administrator enters real rates.
                        AccommodationRate::query()->firstOrCreate(['event_ticket_id' => $ticketId, 'accommodation_period_id' => $period->id], ['price' => null, 'is_enabled' => false]);
                    }
                    $applied[] = "Stay period “{$p['name']}” prepared ({$p['in']} → {$p['out']}, times to be confirmed).";
                }
            }

            if (Event::query()->count() !== $eventsBefore || EventTicket::query()->count() !== $ticketsBefore) {
                throw new \RuntimeException('Safety check failed: the number of events or tickets changed. Rolled back.');
            }

            if ($firstRun) {
                activity('accommodation')->performedOn($event)->withProperties(['applied' => $applied])->log(self::MARKER);
            }

            return ['applied' => $applied, 'report' => $report];
        });
    }

    /** @return list<string> */
    private function identityProblems(Event $event): array
    {
        $norm = fn ($v) => mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $v)));
        $problems = [];
        if ($event->slug !== self::SLUG) {
            $problems[] = "Event #{$event->id} has slug “{$event->slug}”, expected “".self::SLUG.'”.';
        }
        if ($norm($event->name) !== $norm(self::NAME)) {
            $problems[] = "Event #{$event->id} is named “".$this->safe($event->name).'”, expected “'.self::NAME.'”.';
        }
        if (! str_contains($norm($event->location), $norm(self::VENUE))) {
            $problems[] = "Event venue is “".$this->safe($event->location).'”, expected “'.self::VENUE.'”.';
        }
        if ($event->event_date?->toDateString() !== self::START || $event->end_date?->toDateString() !== self::END) {
            $problems[] = 'Event dates are '.($event->event_date?->toDateString() ?? '—').' → '.($event->end_date?->toDateString() ?? '—').', expected '.self::START.' → '.self::END.'.';
        }

        return $problems;
    }

    private function prepared(Event $event): bool
    {
        return Activity::query()->where('log_name', 'accommodation')->where('subject_type', Event::class)->where('subject_id', $event->id)->where('description', self::MARKER)->exists();
    }

    /** Sold quantities per order status for one ticket (linked items; plus unlinked items matching its exact text, reported apart). */
    private function sales(Event $event, EventTicket $t): array
    {
        $rows = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('order_items.event_ticket_id', $t->id)
            ->selectRaw('orders.status as status, CASE WHEN orders.deleted_at IS NULL THEN 0 ELSE 1 END as trashed, SUM(order_items.quantity) as qty')
            ->groupBy('orders.status', 'trashed')->get();
        $out = ['by_status' => [], 'deleted_orders' => 0, 'text_matched_unlinked' => 0];
        foreach ($rows as $r) {
            if ($r->trashed) {
                $out['deleted_orders'] += (int) $r->qty;
            } else {
                $out['by_status'][$r->status] = ($out['by_status'][$r->status] ?? 0) + (int) $r->qty;
            }
        }
        $out['text_matched_unlinked'] = (int) OrderItem::query()->whereNull('event_ticket_id')->where('event_id', $event->id)
            ->whereIn('ticket_name', array_values(array_unique([$event->name.' - '.$t->name, $t->name])))->sum('quantity');
        $out['issued_tickets'] = (int) DB::table('tickets')->whereIn('order_item_id', OrderItem::query()->where('event_ticket_id', $t->id)->select('id'))->count();

        return $out;
    }

    /** @return list<string> */
    private function changes(Event $event, $tickets): array
    {
        $firstRun = ! $this->prepared($event);
        $out = [];
        if ($firstRun && $event->event_type !== Event::TYPE_ACCOMMODATION) {
            $out[] = 'Set event #38 type: '.($event->event_type ?: 'standard').' → accommodation.';
        }
        foreach (self::ACCOMMODATION as $id => [$min, $max]) {
            $t = $tickets->get($id);
            if (! $t) {
                continue;
            }
            if ($firstRun && $t->ticket_category !== EventTicket::ACCOMMODATION) {
                $out[] = "Ticket #{$id}: category {$t->ticket_category} → accommodation.";
            }
            if ($t->minimum_guests === null || $t->maximum_guests === null) {
                $out[] = "Ticket #{$id}: guest capacity {$min}–{$max} (only where empty).";
            }
        }
        if ($firstRun && ! AccommodationPeriod::query()->where('event_id', self::EVENT_ID)->exists()) {
            foreach (self::PERIODS as $p) {
                $out[] = "Create stay “{$p['name']}” {$p['in']} → {$p['out']} (times to be confirmed; not bookable until then).";
            }
            $out[] = 'Create disabled, unpriced rates for the 3 accommodation tickets × 3 stays.';
        }
        $out[] = 'Unchanged: event id/slug/URL/status/media/content, all 9 ticket ids, prices, discounts, limits, statuses, orders, payments, issued tickets, QR codes, scanner history, reports. The accommodation selector stays off.';

        return $out;
    }

    /** @return list<string> */
    private function missing(Event $event, $tickets): array
    {
        $out = ['Check-in and check-out times of each stay (dates are prepared).'];
        foreach (array_keys(self::ACCOMMODATION) as $id) {
            $t = $tickets->get($id);
            if (! $t) {
                continue;
            }
            $label = "Ticket #{$id} (current price EGP ".number_format((float) $t->price, 0).', max '.(int) $t->max_per_order.' per order)';
            if ($t->accommodation_inventory === null) {
                $out[] = "{$label}: number of available units (the per-order maximum is NOT the inventory).";
            }
            $out[] = "{$label}: price for each stay (the current price is only a suggestion).";
        }
        $out[] = 'Then switch on the accommodation selector in the event editor.';

        return $out;
    }

    /** Ticket and event names may carry encoding differences: shown, never compared. */
    private function safe(?string $text): string
    {
        $text = (string) $text;

        return mb_check_encoding($text, 'UTF-8') ? $text : mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
    }
}
