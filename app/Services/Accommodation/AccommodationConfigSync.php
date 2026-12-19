<?php

namespace App\Services\Accommodation;

use App\Models\AccommodationPeriod;
use App\Models\AccommodationRate;
use App\Models\Event;
use App\Models\EventTicket;
use App\Models\OrderItem;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Applies the accommodation part of the event form: stay periods and each accommodation ticket's price per stay.
 *
 * Same rules as ticket types: rows with an id update that record; a stay is removed only when explicitly listed, and a stay that
 * has been sold is switched off instead of deleted. Configuration is never discarded because the event type changes, and
 * sold bookings keep their own snapshot, so editing a stay never rewrites what a customer bought.
 */
final class AccommodationConfigSync
{
    /**
     * @param  array{periods?: array<int, array<string, mixed>>, removed?: array<int, int|string>}  $payload
     * @return array{keys: array<string, int>, deactivated: list<string>}  period key (as sent by the form) => period id
     */
    public function syncPeriods(Event $event, array $payload): array
    {
        $existing = AccommodationPeriod::query()->where('event_id', $event->id)->lockForUpdate()->get()->keyBy('id');
        $rows = array_values(array_filter((array) ($payload['periods'] ?? []), 'is_array'));
        $clean = [];
        $names = [];
        $spans = [];

        foreach ($rows as $i => $row) {
            $id = is_numeric($row['id'] ?? null) ? (int) $row['id'] : null;
            if ($id !== null && ! $existing->has($id)) {
                $this->fail("periods.$i", 'A stay period does not belong to this event. Reload the page and try again.');
            }
            $name = trim((string) ($row['name'] ?? ''));
            if ($name === '' || mb_strlen($name) > 100) {
                $this->fail("periods.$i.name", 'Each stay period needs a name (up to 100 characters).');
            }
            $key = mb_strtolower($name);
            if (isset($names[$key])) {
                $this->fail("periods.$i.name", "Two stay periods are called “{$name}”. Give each one its own name.");
            }
            $names[$key] = true;

            // A date without a time is a draft: kept, shown with the time left empty, never sellable until the time is entered.
            $draft = (trim((string) ($row['check_in_date'] ?? '')) !== '' && trim((string) ($row['check_in_time'] ?? '')) === '')
                || (trim((string) ($row['check_out_date'] ?? '')) !== '' && trim((string) ($row['check_out_time'] ?? '')) === '');
            $in = $this->moment($row['check_in_date'] ?? null, $row['check_in_time'] ?? null, "periods.$i.check_in", $name, 'check-in', $draft);
            $out = $this->moment($row['check_out_date'] ?? null, $row['check_out_time'] ?? null, "periods.$i.check_out", $name, 'check-out', $draft);
            if ($in && $out) {
                if ($out->lte($in)) {
                    $this->fail("periods.$i.check_out", "“{$name}”: check-out must be later than check-in.");
                }
                $span = $in->format('YmdHi').'-'.$out->format('YmdHi');
                if (isset($spans[$span])) {
                    $this->fail("periods.$i.check_in", "“{$name}” has exactly the same dates as “{$spans[$span]}”. Overlapping stays are fine; identical ones are not.");
                }
                $spans[$span] = $name;
            }

            $clean[] = ['id' => $id, 'key' => (string) ($row['key'] ?? ($id ? 'p'.$id : 'row'.$i)), 'name' => $name, 'check_in_at' => $in, 'check_out_at' => $out, 'is_active' => filter_var($row['is_active'] ?? true, FILTER_VALIDATE_BOOLEAN), 'needs_confirmation' => $draft || ! $in || ! $out, 'sort_order' => $i];
        }

        $keys = [];
        foreach ($clean as $row) {
            $attributes = collect($row)->only(['name', 'check_in_at', 'check_out_at', 'is_active', 'needs_confirmation', 'sort_order'])->all();
            if ($row['id']) {
                $period = $existing->get($row['id']);
                $period->fill($attributes);
                if ($period->isDirty()) {
                    $period->save();
                }
            } else {
                $period = $event->accommodationPeriods()->create($attributes);
            }
            $keys[$row['key']] = $period->id;
            $keys['p'.$period->id] = $period->id;
        }

        $deactivated = [];
        foreach ((array) ($payload['removed'] ?? []) as $raw) {
            $period = is_numeric($raw) ? $existing->get((int) $raw) : null;
            if (! $period) {
                $this->fail('periods', 'A stay period marked for removal does not belong to this event.');
            }
            if (in_array($period->id, array_column($clean, 'id'), true)) {
                continue;
            }
            if (OrderItem::query()->where('accommodation_period_id', $period->id)->exists()) {
                // Sold: keep it (bookings and reports refer to it), only stop selling it.
                $period->forceFill(['is_active' => false])->save();
                $deactivated[] = $period->name;
            } else {
                $period->delete();
            }
        }

        return ['keys' => $keys, 'deactivated' => $deactivated];
    }

    /**
     * Saves the price matrix of one accommodation ticket.
     *
     * @param  array<int, array{period_key?: string, period_id?: int, price?: mixed, enabled?: mixed}>  $rates
     * @param  array<string, int>  $periodKeys
     */
    public function syncRates(EventTicket $ticket, array $rates, array $periodKeys, string $field): void
    {
        $validIds = AccommodationPeriod::query()->where('event_id', $ticket->event_id)->pluck('id')->all();
        foreach ($rates as $rate) {
            if (! is_array($rate)) {
                continue;
            }
            $periodId = $periodKeys[(string) ($rate['period_key'] ?? '')] ?? (is_numeric($rate['period_id'] ?? null) ? (int) $rate['period_id'] : null);
            if (! $periodId || ! in_array($periodId, $validIds, true)) {
                continue; // a stay removed in the same save
            }
            $rawPrice = $rate['price'] ?? null;
            $price = ($rawPrice === null || $rawPrice === '') ? null : $rawPrice;
            if ($price !== null && (! is_numeric($price) || (float) $price < 0 || (float) $price > 99999999)) {
                $this->fail($field, "{$ticket->name}: enter a valid price for each enabled stay.");
            }
            $enabled = filter_var($rate['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
            if ($enabled && $price === null) {
                $this->fail($field, "{$ticket->name}: an enabled stay needs a price.");
            }

            AccommodationRate::query()->updateOrCreate(
                ['event_ticket_id' => $ticket->id, 'accommodation_period_id' => $periodId],
                ['price' => $price === null ? null : round((float) $price, 2), 'is_enabled' => $enabled],
            );
        }
    }

    /** Live period-based accommodation bookings of an event (switching the event back to standard is refused while they exist). */
    public function hasLiveStayBookings(Event $event): bool
    {
        return OrderItem::query()->where('event_id', $event->id)->whereNotNull('accommodation_period_id')
            ->whereHas('order', fn ($o) => $o->whereIn('status', AccommodationInventory::HOLDING_STATUSES))->exists();
    }

    private function moment(mixed $date, mixed $time, string $field, string $name, string $label, bool $draft = false): ?Carbon
    {
        $date = trim((string) $date);
        $time = trim((string) $time);
        if ($date === '' && $time === '') {
            return null;
        }
        if ($draft && $date !== '' && $time === '') {
            $time = '00:00';
        }
        if ($date === '' || $time === '') {
            $this->fail($field, "“{$name}”: set both the {$label} date and time.");
        }
        try {
            return Carbon::createFromFormat('Y-m-d H:i', $date.' '.substr($time, 0, 5), config('app.timezone'))->second(0);
        } catch (\Throwable) {
            $this->fail($field, "“{$name}”: the {$label} date or time is not valid.");
        }
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
