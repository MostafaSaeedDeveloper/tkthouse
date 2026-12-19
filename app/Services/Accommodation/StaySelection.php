<?php

namespace App\Services\Accommodation;

use App\Models\Event;
use App\Models\StayPeriod;
use App\Models\StayRate;
use App\Models\StayUnitType;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Turns a stay request (one published period + quantities per unit type) into a checkout selection. The single place that
 * enforces what may be booked on an accommodation listing. Only ids and counts are trusted from the browser; names, prices
 * and limits are always read again from the database. A selection carries one "unit" per physical unit to be booked.
 */
class StaySelection
{
    public const KIND = 'stay';

    /** @return array{kind: string, event_id: int, event_name: string, requires_approval: bool, period_id: int, units: list<array<string, mixed>>} */
    public function fromEncoded(Event $event, string $encoded): array
    {
        $decoded = base64_decode(strtr($encoded, '-_', '+/'), true);
        $payload = $decoded === false ? null : json_decode($decoded, true);
        if (! is_array($payload)) {
            throw ValidationException::withMessages(['cart' => 'Invalid booking data.']);
        }

        $periodId = (int) ($payload['period'] ?? 0);
        $requested = [];
        foreach ((array) ($payload['units'] ?? []) as $typeId => $qty) {
            $typeId = (int) $typeId;
            $qty = (int) $qty;
            if ($typeId > 0 && $qty > 0) {
                $requested[$typeId] = ($requested[$typeId] ?? 0) + min($qty, 1000);
            }
        }

        return $this->build($event, $periodId, $requested);
    }

    /** @param array<int, int> $requested unit_type_id => quantity */
    public function build(Event $event, int $periodId, array $requested, bool $checkStock = true): array
    {
        if (! $event->isAccommodation()) {
            throw ValidationException::withMessages(['cart' => 'This event does not offer accommodation booking.']);
        }
        if (! $event->staySalesOpen()) {
            throw ValidationException::withMessages(['cart' => 'Accommodation booking is closed for this listing.']);
        }

        $period = StayPeriod::query()->where('event_id', $event->id)->whereKey($periodId)->first();
        if (! $period || ! $period->isOpenForSale()) {
            throw ValidationException::withMessages(['cart' => 'The selected stay is no longer available. Please choose again.']);
        }

        $requested = array_filter($requested, fn ($q) => $q > 0);
        if ($requested === []) {
            throw ValidationException::withMessages(['cart' => 'Please select at least one unit.']);
        }

        $types = StayUnitType::query()->where('event_id', $event->id)->whereIn('id', array_keys($requested))->get()->keyBy('id');
        $rates = StayRate::query()->where('event_id', $event->id)->where('stay_period_id', $period->id)
            ->whereIn('stay_unit_type_id', array_keys($requested))->get()->keyBy('stay_unit_type_id');
        $free = $checkStock ? app(StayInventory::class)->availability($event, $period) : [];
        $overStocked = StaySetup::overStockedTypeIds($event);

        $units = [];
        foreach ($requested as $typeId => $qty) {
            $type = $types->get($typeId);
            $rate = $rates->get($typeId);
            if (! $type || $type->status !== 'on_sale' || ! $rate || ! $rate->isSellable()) {
                throw ValidationException::withMessages(['cart' => 'One of the selected options is not available for '.$period->name.'.']);
            }
            if (in_array($type->id, $overStocked, true)) {
                // The organiser lowered the confirmed stock below the unit records: no sale until the setup is reconciled.
                throw ValidationException::withMessages(['cart' => "{$type->name} is temporarily unavailable. Please try again later."]);
            }
            if ($qty > $type->maxPerOrder()) {
                throw ValidationException::withMessages(['cart' => "Maximum {$type->maxPerOrder()} {$type->name} per order."]);
            }
            if ($checkStock && ($free[$typeId] ?? 0) < $qty) {
                $left = (int) ($free[$typeId] ?? 0);
                throw ValidationException::withMessages(['cart' => $left === 0 ? "{$type->name} is fully booked for {$period->name}." : "Only {$left} {$type->name} left for {$period->name}."]);
            }

            for ($i = 0; $i < $qty; $i++) {
                $units[] = [
                    'kind' => self::KIND,
                    'ticket_id' => $type->id, // pricing groups lines by this key; for stays it is the unit type id
                    'stay_unit_type_id' => $type->id,
                    'stay_period_id' => $period->id,
                    'stay_rate_id' => $rate->id,
                    'ticket_name' => $type->name.' · '.$period->name,
                    'ticket_price' => round((float) $rate->amount, 2), // one unit for the whole period; never per guest or per night
                    'is_couple' => false,
                    'gender' => null,
                    'event_name' => $event->name,
                ];
            }
        }

        return [
            'kind' => self::KIND,
            'event_id' => $event->id,
            'event_name' => $event->name,
            'requires_approval' => (bool) $event->requires_booking_approval,
            'period_id' => $period->id,
            'units' => $units,
        ];
    }

    /** Rebuilds a stored stay selection from current data (current rates, limits, status). Stock is re-checked advisory. */
    public function revalidate(Event $event, Collection $units, bool $checkStock = true): array
    {
        $periods = $units->pluck('stay_period_id')->unique();
        if ($periods->count() !== 1 || $units->contains(fn ($u) => ($u['kind'] ?? null) !== self::KIND)) {
            throw ValidationException::withMessages(['cart' => 'Invalid booking selection.']);
        }
        $requested = $units->groupBy(fn ($u) => (int) ($u['stay_unit_type_id'] ?? 0))->map->count()->all();

        return $this->build($event, (int) $periods->first(), $requested, $checkStock);
    }

    public static function isStaySelection(array|Collection $units): bool
    {
        return collect($units)->contains(fn ($u) => is_array($u) && ($u['kind'] ?? null) === self::KIND);
    }
}
