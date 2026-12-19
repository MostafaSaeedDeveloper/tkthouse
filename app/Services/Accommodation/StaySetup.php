<?php

namespace App\Services\Accommodation;

use App\Models\Event;
use App\Models\StayActivity;
use App\Models\StayLegacyDecision;
use App\Models\StayPeriod;
use App\Models\StayRate;
use App\Models\StayReservation;
use App\Models\StaySourceMapping;
use App\Models\StayUnit;
use App\Models\StayUnitType;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Organiser configuration of an accommodation listing: periods, unit types, physical units and the rate matrix, plus the
 * readiness checklist that decides whether sales may open. Drafts may be incomplete; opening sales may not.
 */
class StaySetup
{
    /* ------------------------------------------------------------------ readiness */

    /**
     * @return array{ready: bool, blocking: list<string>, warnings: list<string>, counts: array<string, int>}
     */
    public function readiness(Event $event): array
    {
        $blocking = [];
        $warnings = [];

        if (! $event->isAccommodation()) {
            return ['ready' => false, 'blocking' => ['This event is not an accommodation listing.'], 'warnings' => [], 'counts' => []];
        }
        if (trim((string) $event->location) === '') {
            $blocking[] = 'Add the venue / location.';
        }

        $periods = $event->stayPeriods()->get();
        $types = $event->stayUnitTypes()->get();
        $rates = StayRate::query()->where('event_id', $event->id)->get();
        $units = StayUnit::query()->where('event_id', $event->id)->where('is_active', true)->get();

        if ($periods->isEmpty()) {
            $blocking[] = 'Add at least one stay period (e.g. Night 1).';
        }
        foreach ($periods as $p) {
            if (! $p->hasTimes()) {
                $blocking[] = "Period “{$p->name}”: arrival and departure times are missing.";
            } elseif ($p->ends_at <= $p->starts_at) {
                $blocking[] = "Period “{$p->name}”: departure must be after arrival.";
            } elseif (! $p->is_confirmed) {
                $blocking[] = "Period “{$p->name}”: dates and times are not confirmed by the organiser yet.";
            }
        }
        $openPeriods = $periods->filter(fn (StayPeriod $p) => $p->sales_status === 'open' && $p->is_confirmed && $p->hasTimes());
        if ($periods->isNotEmpty() && $openPeriods->isEmpty()) {
            $blocking[] = 'Open sales for at least one confirmed period.';
        }

        if ($types->isEmpty()) {
            $blocking[] = 'Add at least one unit type (e.g. Hut).';
        }
        $onSale = $types->where('status', 'on_sale');
        if ($types->isNotEmpty() && $onSale->isEmpty()) {
            $blocking[] = 'Put at least one unit type on sale.';
        }
        foreach ($types as $t) {
            $active = $units->where('stay_unit_type_id', $t->id)->count();
            if ($t->status === 'on_sale' && $active === 0) {
                $blocking[] = "“{$t->name}”: no physical units yet. Generate units from the confirmed stock count.";
            }
            if ($t->inventory_target === null) {
                ($t->status === 'on_sale' ? $blocking[] = "“{$t->name}”: the real stock count is not confirmed." : $warnings[] = "“{$t->name}”: stock count not confirmed.");
            } elseif ($active > (int) $t->inventory_target) {
                // More unit records than the confirmed stock: never sold above the confirmed count, and sales stay closed until fixed.
                $excess = $active - (int) $t->inventory_target;
                $busyUnits = $this->busyUnitCount($t);
                $fix = "Deactivate {$excess} unit(s): Unit types → “Generate units” with {$t->inventory_target}, or confirm {$active} if that is the real count.";
                if ($busyUnits > $t->inventory_target) {
                    $fix .= " {$busyUnits} units carry current or future bookings: move or cancel the extra bookings first.";
                }
                $blocking[] = "“{$t->name}”: {$active} active units but the confirmed stock is {$t->inventory_target}. {$fix}";
            } elseif ($active < (int) $t->inventory_target) {
                $warnings[] = "“{$t->name}”: only {$active} active units for a confirmed stock of {$t->inventory_target}; only {$active} can be sold. Generate or import the missing units.";
            }
            if (! $t->capacity_min && ! $t->capacity_max) {
                $warnings[] = "“{$t->name}”: guest capacity is not set.";
            }
        }

        $sellable = $rates->filter(fn (StayRate $r) => $r->isSellable()
            && $onSale->contains('id', $r->stay_unit_type_id) && $openPeriods->contains('id', $r->stay_period_id));
        if ($onSale->isNotEmpty() && $openPeriods->isNotEmpty() && $sellable->isEmpty()) {
            $blocking[] = 'Enter and enable at least one rate for an open period and an on-sale unit type.';
        }
        $suggested = $rates->where('is_suggested', true)->count();
        if ($suggested > 0) {
            $warnings[] = "{$suggested} suggested rate(s) copied from the source listing still need confirmation (they are not bookable).";
        }

        // A listing linked to a legacy source can only open through the reviewed cutover.
        if ($event->setup_key) {
            $cut = app(StayCutover::class)->checklist($event);
            foreach ($cut['blocking'] as $b) {
                $blocking[] = $b;
            }
        }

        return [
            'ready' => $blocking === [],
            'blocking' => array_values(array_unique($blocking)),
            'warnings' => array_values(array_unique($warnings)),
            'counts' => [
                'periods' => $periods->count(),
                'open_periods' => $openPeriods->count(),
                'unit_types' => $types->count(),
                'units' => $units->count(),
                'sellable_rates' => $sellable->count(),
            ],
        ];
    }

    /* ------------------------------------------------------------------ periods */

    /**
     * Upserts periods by id (ids must belong to this event). Each row: name, start_date, start_time, end_date, end_time,
     * sales_status, is_confirmed. Times are LOCAL to the listing timezone.
     *
     * @param list<array<string, mixed>> $rows
     */
    public function savePeriods(Event $event, array $rows, User $actor): void
    {
        $tz = $event->stayTimezone();
        DB::transaction(function () use ($event, $rows, $actor, $tz) {
            $existing = StayPeriod::query()->where('event_id', $event->id)->lockForUpdate()->get()->keyBy('id');
            $seenNames = [];
            $seenIntervals = [];
            foreach (array_values($rows) as $i => $row) {
                $id = (int) ($row['id'] ?? 0);
                if ($id && ! $existing->has($id)) {
                    throw ValidationException::withMessages(["periods.$i.id" => 'This period does not belong to this listing. Reload the page.']);
                }
                $name = trim((string) ($row['name'] ?? ''));
                if ($name === '') {
                    throw ValidationException::withMessages(["periods.$i.name" => 'Each period needs a name.']);
                }
                $key = mb_strtolower($name);
                if (isset($seenNames[$key])) {
                    throw ValidationException::withMessages(["periods.$i.name" => "Two periods are called “{$name}”."]);
                }
                $seenNames[$key] = true;

                [$startDate, $endDate, $start, $end] = $this->parseWindow($row, $i, $tz);
                if ($start && $end) {
                    $sig = $start->toIso8601String().'|'.$end->toIso8601String();
                    if (isset($seenIntervals[$sig])) {
                        throw ValidationException::withMessages(["periods.$i.start_time" => "“{$name}” has exactly the same arrival and departure as “{$seenIntervals[$sig]}”."]);
                    }
                    $seenIntervals[$sig] = $name;
                }
                $confirmed = filter_var($row['is_confirmed'] ?? false, FILTER_VALIDATE_BOOL);
                $open = ($row['sales_status'] ?? 'closed') === 'open';
                if (($confirmed || $open) && (! $start || ! $end)) {
                    throw ValidationException::withMessages(["periods.$i.start_time" => "“{$name}” needs arrival and departure times before it can be confirmed or opened."]);
                }
                if ($open && ! $confirmed) {
                    throw ValidationException::withMessages(["periods.$i.sales_status" => "Confirm the dates of “{$name}” before opening its sales."]);
                }

                $attributes = [
                    'name' => $name,
                    'start_date' => $startDate,
                    'end_date' => $endDate,
                    'starts_at' => $start?->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s'),
                    'ends_at' => $end?->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s'),
                    'timezone' => $tz,
                    'sales_status' => $open ? 'open' : 'closed',
                    'is_confirmed' => $confirmed,
                    'sort_order' => $i,
                ];
                $period = $id ? $existing->get($id) : new StayPeriod(['event_id' => $event->id, 'key' => $this->uniqueKey(StayPeriod::class, $event->id, $name)]);
                $before = $period->exists ? $period->only(array_keys($attributes)) : null;
                $period->fill($attributes);
                $period->event_id = $event->id;
                if (! $period->exists || $period->isDirty()) {
                    $period->save();
                    StayActivity::record($before ? 'period_updated' : 'period_created', ['event_id' => $event->id, 'actor_user_id' => $actor->id,
                        'properties' => ['period_id' => $period->id, 'name' => $name, 'changes' => $period->getChanges()]]);
                }
            }
        });
    }

    /** @return array{0: ?string, 1: ?string, 2: ?CarbonImmutable, 3: ?CarbonImmutable} */
    private function parseWindow(array $row, int $i, string $tz): array
    {
        $sd = trim((string) ($row['start_date'] ?? ''));
        $ed = trim((string) ($row['end_date'] ?? ''));
        $st = trim((string) ($row['start_time'] ?? ''));
        $et = trim((string) ($row['end_time'] ?? ''));
        foreach (['start_date' => $sd, 'end_date' => $ed] as $f => $v) {
            if ($v !== '' && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
                throw ValidationException::withMessages(["periods.$i.$f" => 'Use a date like 2026-12-31.']);
            }
        }
        foreach (['start_time' => $st, 'end_time' => $et] as $f => $v) {
            if ($v !== '' && ! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v)) {
                throw ValidationException::withMessages(["periods.$i.$f" => 'Use a 24-hour local time like 14:00.']);
            }
        }
        if ($sd !== '' && $ed !== '' && $ed < $sd) {
            throw ValidationException::withMessages(["periods.$i.end_date" => 'Departure date must not be before arrival date.']);
        }
        $start = $sd !== '' && $st !== '' ? CarbonImmutable::createFromFormat('Y-m-d H:i', "$sd $st", $tz) : null;
        $end = $ed !== '' && $et !== '' ? CarbonImmutable::createFromFormat('Y-m-d H:i', "$ed $et", $tz) : null;
        if ($start && $end && $end->lte($start)) {
            throw ValidationException::withMessages(["periods.$i.end_time" => 'Departure must be after arrival.']);
        }

        return [$sd ?: null, $ed ?: null, $start, $end];
    }

    /** Applies the same local arrival / departure time to every period (per-period overrides stay editable afterwards). */
    public function applyCommonTimes(Event $event, string $arrival, string $departure, User $actor, bool $onlyMissing = true): int
    {
        $rows = $event->stayPeriods()->get()->map(function (StayPeriod $p) use ($arrival, $departure, $onlyMissing) {
            $ls = $p->localStart();
            $le = $p->localEnd();

            return [
                'id' => $p->id, 'name' => $p->name,
                'start_date' => $p->start_date?->format('Y-m-d') ?? $ls?->format('Y-m-d'),
                'end_date' => $p->end_date?->format('Y-m-d') ?? $le?->format('Y-m-d'),
                'start_time' => $onlyMissing && $ls ? $ls->format('H:i') : $arrival,
                'end_time' => $onlyMissing && $le ? $le->format('H:i') : $departure,
                'sales_status' => $p->sales_status, 'is_confirmed' => $p->is_confirmed,
            ];
        })->all();
        $this->savePeriods($event, $rows, $actor);

        return count($rows);
    }

    /* ------------------------------------------------------------------ unit types */

    /** @param list<array<string, mixed>> $rows */
    public function saveUnitTypes(Event $event, array $rows, User $actor): void
    {
        DB::transaction(function () use ($event, $rows, $actor) {
            $existing = StayUnitType::query()->where('event_id', $event->id)->lockForUpdate()->get()->keyBy('id');
            $seen = [];
            foreach (array_values($rows) as $i => $row) {
                $id = (int) ($row['id'] ?? 0);
                if ($id && ! $existing->has($id)) {
                    throw ValidationException::withMessages(["types.$i.id" => 'This unit type does not belong to this listing.']);
                }
                $name = trim((string) ($row['name'] ?? ''));
                if ($name === '' || mb_strlen($name) > 120) {
                    throw ValidationException::withMessages(["types.$i.name" => 'Each unit type needs a name (max 120 characters).']);
                }
                if (isset($seen[mb_strtolower($name)])) {
                    throw ValidationException::withMessages(["types.$i.name" => "Two unit types are called “{$name}”."]);
                }
                $seen[mb_strtolower($name)] = true;
                $min = $this->intOrNull($row['capacity_min'] ?? null, 1, 50, "types.$i.capacity_min");
                $max = $this->intOrNull($row['capacity_max'] ?? null, 1, 50, "types.$i.capacity_max");
                if ($min && $max && $max < $min) {
                    throw ValidationException::withMessages(["types.$i.capacity_max" => 'Maximum guests must be at least the minimum.']);
                }
                $status = in_array($row['status'] ?? 'draft', StayUnitType::STATUSES, true) ? $row['status'] : 'draft';
                $attributes = [
                    'name' => $name,
                    'capacity_min' => $min,
                    'capacity_max' => $max,
                    'inventory_target' => $this->intOrNull($row['inventory_target'] ?? null, 0, 5000, "types.$i.inventory_target"),
                    'max_per_order' => $this->intOrNull($row['max_per_order'] ?? null, 1, 100, "types.$i.max_per_order"),
                    'status' => $status,
                    'short_text' => mb_substr(trim((string) ($row['short_text'] ?? '')), 0, 255) ?: null,
                    'booking_terms' => trim((string) ($row['booking_terms'] ?? '')) ?: null,
                    'sort_order' => $i,
                ];
                $type = $id ? $existing->get($id) : new StayUnitType(['event_id' => $event->id, 'key' => $this->uniqueKey(StayUnitType::class, $event->id, $name)]);
                $type->fill($attributes);
                $type->event_id = $event->id;
                if (! $type->exists || $type->isDirty()) {
                    $created = ! $type->exists;
                    $type->save();
                    StayActivity::record($created ? 'unit_type_created' : 'unit_type_updated', ['event_id' => $event->id, 'actor_user_id' => $actor->id,
                        'properties' => ['unit_type_id' => $type->id, 'name' => $name, 'changes' => $type->getChanges()]]);
                }
            }
        });
    }

    private function intOrNull(mixed $v, int $min, int $max, string $field): ?int
    {
        if ($v === null || trim((string) $v) === '') {
            return null;
        }
        if (! is_numeric($v) || (int) $v != $v || (int) $v < $min || (int) $v > $max) {
            throw ValidationException::withMessages([$field => "Enter a whole number between {$min} and {$max}."]);
        }

        return (int) $v;
    }

    /* ------------------------------------------------------------------ physical units */

    /**
     * Brings the ACTIVE units of a type to $count once. New units get stable codes (PREFIX-01…). A reduction deactivates only
     * units with no current or future commitment (held, confirmed, checked in); occupied or held units are never removed.
     *
     * @return array{created: int, reactivated: int, deactivated: int, kept_busy: int}
     */
    public function generateUnits(StayUnitType $type, int $count, User $actor, ?string $prefix = null): array
    {
        if ($count < 0 || $count > 5000) {
            throw ValidationException::withMessages(['count' => 'Enter a stock count between 0 and 5000.']);
        }
        $prefix = strtoupper(Str::slug($prefix ?: $type->name, '')) ?: 'UNIT';
        $out = ['created' => 0, 'reactivated' => 0, 'deactivated' => 0, 'kept_busy' => 0];

        DB::transaction(function () use ($type, $count, $actor, $prefix, &$out) {
            app(StayInventory::class)->lockListings([$type->event_id]); // same lock order as checkout: listing, then units
            $units = StayUnit::query()->where('stay_unit_type_id', $type->id)->orderBy('id')->lockForUpdate()->get();
            $active = $units->where('is_active', true)->values();

            if ($active->count() < $count) {
                $need = $count - $active->count();
                foreach ($units->where('is_active', false)->take($need) as $u) {
                    $u->forceFill(['is_active' => true])->save();
                    $out['reactivated']++;
                    $need--;
                }
                $n = $units->count();
                while ($need > 0) {
                    $n++;
                    $code = $prefix.'-'.str_pad((string) $n, 2, '0', STR_PAD_LEFT);
                    while (StayUnit::query()->where('event_id', $type->event_id)->where('code', $code)->exists()) {
                        $n++;
                        $code = $prefix.'-'.str_pad((string) $n, 2, '0', STR_PAD_LEFT);
                    }
                    StayUnit::query()->create(['event_id' => $type->event_id, 'stay_unit_type_id' => $type->id, 'code' => $code, 'label' => $type->name.' '.str_pad((string) $n, 2, '0', STR_PAD_LEFT), 'is_active' => true, 'sort_order' => $n]);
                    $out['created']++;
                    $need--;
                }
            } elseif ($active->count() > $count) {
                $excess = $active->count() - $count;
                foreach ($active->reverse() as $u) {
                    if ($excess === 0) {
                        break;
                    }
                    $busy = StayReservation::query()->where('stay_unit_id', $u->id)->where('ends_at', '>', now())
                        ->where(fn ($q) => $q->whereIn('status', [StayReservation::CONFIRMED, StayReservation::CHECKED_IN])
                            ->orWhere(fn ($h) => $h->where('status', StayReservation::HELD)->where(fn ($e) => $e->whereNull('hold_expires_at')->orWhere('hold_expires_at', '>', now()))))
                        ->exists();
                    if ($busy) {
                        $out['kept_busy']++;

                        continue;
                    }
                    $u->forceFill(['is_active' => false])->save();
                    $out['deactivated']++;
                    $excess--;
                }
            }
            $type->forceFill(['inventory_target' => $count])->save();
            StayActivity::record('units_generated', ['event_id' => $type->event_id, 'actor_user_id' => $actor->id,
                'properties' => ['unit_type_id' => $type->id, 'target' => $count] + $out]);
        });

        return $out;
    }

    /**
     * Imports real unit codes (one per line). Existing codes are kept (re-activated); new ones created. Codes are stable identifiers.
     *
     * @return array{created: int, existing: int, invalid: list<string>}
     */
    public function importUnitCodes(StayUnitType $type, string $text, User $actor): array
    {
        $codes = collect(preg_split('/[\r\n,;]+/', $text))->map(fn ($c) => strtoupper(trim((string) $c)))->filter()->unique()->values();
        $out = ['created' => 0, 'existing' => 0, 'invalid' => []];
        DB::transaction(function () use ($type, $codes, $actor, &$out) {
            app(StayInventory::class)->lockListings([$type->event_id]);
            foreach ($codes as $code) {
                if (! preg_match('/^[A-Z0-9][A-Z0-9\-_.]{0,63}$/', $code)) {
                    $out['invalid'][] = $code;

                    continue;
                }
                $unit = StayUnit::query()->where('event_id', $type->event_id)->where('code', $code)->lockForUpdate()->first();
                if ($unit) {
                    if ((int) $unit->stay_unit_type_id !== (int) $type->id) {
                        $out['invalid'][] = $code.' (belongs to another type)';

                        continue;
                    }
                    $unit->forceFill(['is_active' => true])->save();
                    $out['existing']++;

                    continue;
                }
                StayUnit::query()->create(['event_id' => $type->event_id, 'stay_unit_type_id' => $type->id, 'code' => $code, 'label' => $code, 'is_active' => true,
                    'sort_order' => (int) StayUnit::query()->where('stay_unit_type_id', $type->id)->max('sort_order') + 1]);
                $out['created']++;
            }
            $type->forceFill(['inventory_target' => StayUnit::query()->where('stay_unit_type_id', $type->id)->where('is_active', true)->count()])->save();
            StayActivity::record('units_imported', ['event_id' => $type->event_id, 'actor_user_id' => $actor->id, 'properties' => ['unit_type_id' => $type->id] + $out]);
        });

        return $out;
    }

    /* ------------------------------------------------------------------ rates */

    /**
     * Saves the rate matrix. $matrix[type_id][period_id] = ['amount' => '3500' | '', 'enabled' => bool, 'confirm' => bool].
     * Blank = unavailable (never free). Rates of other events are refused. Sold reservations keep their own price snapshot.
     */
    public function saveRates(Event $event, array $matrix, User $actor): void
    {
        DB::transaction(function () use ($event, $matrix, $actor) {
            $types = StayUnitType::query()->where('event_id', $event->id)->pluck('id')->flip();
            $periods = StayPeriod::query()->where('event_id', $event->id)->pluck('id')->flip();
            foreach ($matrix as $typeId => $cols) {
                foreach ((array) $cols as $periodId => $cell) {
                    if (! $types->has((int) $typeId) || ! $periods->has((int) $periodId)) {
                        throw ValidationException::withMessages(['rates' => 'A rate refers to a unit type or period of another listing.']);
                    }
                    $raw = trim((string) ($cell['amount'] ?? ''));
                    if ($raw !== '' && (! is_numeric($raw) || (float) $raw < 0 || (float) $raw > 10000000)) {
                        throw ValidationException::withMessages(["rates.$typeId.$periodId" => 'Enter a price (0 or more) or leave it empty for “not available”.']);
                    }
                    $amount = $raw === '' ? null : round((float) $raw, 2);
                    $rate = StayRate::query()->where('stay_unit_type_id', (int) $typeId)->where('stay_period_id', (int) $periodId)->lockForUpdate()->first()
                        ?? new StayRate(['event_id' => $event->id, 'stay_unit_type_id' => (int) $typeId, 'stay_period_id' => (int) $periodId, 'currency' => 'EGP']);
                    $wasSuggested = (bool) $rate->is_suggested;
                    $confirm = filter_var($cell['confirm'] ?? false, FILTER_VALIDATE_BOOL);
                    $rate->amount = $amount;
                    $rate->is_enabled = $amount !== null && filter_var($cell['enabled'] ?? false, FILTER_VALIDATE_BOOL);
                    // A suggested value stays a suggestion until the organiser explicitly confirms it (or changes the amount).
                    $rate->is_suggested = $wasSuggested && ! $confirm && ! $rate->isDirty('amount');
                    if ($rate->is_suggested) {
                        $rate->is_enabled = false;
                    }
                    if (! $rate->exists && $amount === null) {
                        continue;
                    }
                    if (! $rate->exists || $rate->isDirty()) {
                        $rate->save();
                        StayActivity::record('rate_saved', ['event_id' => $event->id, 'actor_user_id' => $actor->id,
                            'properties' => ['unit_type_id' => (int) $typeId, 'period_id' => (int) $periodId, 'amount' => $amount, 'enabled' => $rate->is_enabled]]);
                    }
                }
            }
        });
    }

    /* ------------------------------------------------------------------ sales switch */

    /** Opens a NON-linked listing for sale (linked listings use StayCutover::activate). */
    public function openSales(Event $event, User $actor): void
    {
        if ($event->setup_key) {
            throw ValidationException::withMessages(['event' => 'This listing is linked to an existing event: open it from the cutover review.']);
        }
        $ready = $this->readiness($event);
        if (! $ready['ready']) {
            throw ValidationException::withMessages(['event' => 'Sales cannot open yet: '.implode(' ', $ready['blocking'])]);
        }
        $event->forceFill(['status' => 'active', 'stay_sales_paused_at' => null])->save();
        StayActivity::record('sales_opened', ['event_id' => $event->id, 'actor_user_id' => $actor->id]);
    }

    /** Stops NEW stay sales at once (checkout re-checks it under lock). Confirmed reservations, history and staff access stay. */
    public function pause(Event $event, User $actor, ?string $reason = null): void
    {
        $event->forceFill(['stay_sales_paused_at' => now()])->save();
        StayActivity::record('sales_paused', ['event_id' => $event->id, 'actor_user_id' => $actor->id, 'properties' => array_filter(['reason' => $reason])]);
    }

    /**
     * Reopens a paused listing. A LINKED listing may only resume while every mapped old product is still retired from sale
     * (re-verified under the same locks checkout and activation take). Once the old products were restored, only a fresh,
     * authorised cutover (accommodation.cutover, full reconciliation, atomic retirement) can reopen it.
     */
    public function resume(Event $event, User $actor): void
    {
        DB::transaction(function () use ($event, $actor) {
            $event = Event::query()->lockForUpdate()->findOrFail($event->id);
            if ($event->setup_key) {
                $open = app(StayCutover::class)->lockAndListSellableLegacyOffers($event);
                if ($open !== []) {
                    throw ValidationException::withMessages(['event' => 'The old accommodation products (#'.implode(', #', $open).') are on sale again, so this listing cannot simply resume: both channels would sell the same units. Reopen it from Review & cutover → Activate (needs the accommodation.cutover permission).']);
                }
            }
            $ready = $this->readiness($event);
            if (! $ready['ready']) {
                throw ValidationException::withMessages(['event' => 'Sales cannot reopen yet: '.implode(' ', $ready['blocking'])]);
            }
            $event->forceFill(['stay_sales_paused_at' => null])->save();
            StayActivity::record('sales_resumed', ['event_id' => $event->id, 'actor_user_id' => $actor->id]);
        });
    }

    /* ------------------------------------------------------------------ helpers */

    /** Active units of a type that carry a current or future commitment (held, confirmed, checked in or a paid conflict on it). */
    public function busyUnitCount(StayUnitType $type): int
    {
        return StayReservation::query()->where('stay_unit_type_id', $type->id)->whereNotNull('stay_unit_id')->where('ends_at', '>', now())
            ->whereHas('unit', fn ($u) => $u->where('is_active', true))
            ->where(fn ($q) => $q->whereIn('status', [StayReservation::CONFIRMED, StayReservation::CHECKED_IN])
                ->orWhere(fn ($h) => $h->where('status', StayReservation::HELD)->where(fn ($e) => $e->whereNull('hold_expires_at')->orWhere('hold_expires_at', '>', now()))))
            ->distinct()->count('stay_unit_id');
    }

    /** Unit types whose active unit records exceed the confirmed stock (sales of those types are refused until reconciled). */
    public static function overStockedTypeIds(Event $event): array
    {
        return StayUnitType::query()->where('event_id', $event->id)->whereNotNull('inventory_target')
            ->withCount(['units as active_units' => fn ($q) => $q->where('is_active', true)])->get()
            ->filter(fn ($t) => $t->active_units > (int) $t->inventory_target)->pluck('id')->all();
    }

    public function uniqueKey(string $model, int $eventId, string $name): string
    {
        $base = Str::slug($name) ?: 'item';
        $key = $base;
        $n = 2;
        while ($model::query()->where('event_id', $eventId)->where('key', $key)->exists()) {
            $key = $base.'-'.$n++;
        }

        return $key;
    }

    /** Preview rows for the public cards: what a guest would see per period (published only). */
    public function preview(Event $event): Collection
    {
        $inventory = app(StayInventory::class);
        $types = $event->stayUnitTypes()->get();
        $rates = StayRate::query()->where('event_id', $event->id)->get()->groupBy('stay_period_id');

        return $event->stayPeriods()->get()->map(function (StayPeriod $p) use ($inventory, $event, $types, $rates) {
            $free = $inventory->availability($event, $p);

            return [
                'period' => $p,
                'published' => $p->isOpenForSale(),
                'types' => $types->map(fn ($t) => [
                    'type' => $t,
                    'rate' => ($rates->get($p->id) ?? collect())->firstWhere('stay_unit_type_id', $t->id),
                    'free' => (int) ($free[$t->id] ?? 0),
                ]),
            ];
        });
    }

    public function legacyDecisionCount(Event $event): int
    {
        return StayLegacyDecision::query()->where('event_id', $event->id)->count();
    }

    public function mappingCount(Event $event): int
    {
        return StaySourceMapping::query()->where('event_id', $event->id)->count();
    }
}
