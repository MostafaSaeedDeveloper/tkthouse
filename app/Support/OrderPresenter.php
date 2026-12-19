<?php

namespace App\Support;

use App\Models\Order;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Display-only helpers for the admin order screens. Nothing here writes data or decides access;
 * ticket types are dynamic, so ticket names are never parsed to guess a "type" or category.
 */
final class OrderPresenter
{
    /** Customer-facing reference: digits of the order number (falls back to the raw value). */
    public static function number(Order $order): string
    {
        return preg_replace('/\D+/', '', (string) $order->order_number) ?: (string) $order->order_number;
    }

    /**
     * Distinct event names on the order. Uses the stored event relation; orders created before
     * `order_items.event_id` existed fall back to the "Event - Ticket" prefix of the stored ticket name.
     */
    public static function eventNames(Order $order): Collection
    {
        return $order->items
            ->map(function ($item) {
                if ($item->relationLoaded('event') && $item->event) {
                    return trim((string) $item->event->name);
                }

                $name = (string) $item->ticket_name;

                return str_contains($name, ' - ') ? trim((string) Str::before($name, ' - ')) : null;
            })
            ->filter()
            ->unique()
            ->values();
    }

    /** Total number of tickets (sum of item quantities). */
    public static function ticketCount(Order $order): int
    {
        return (int) $order->items->sum(fn ($item) => max(1, (int) $item->quantity));
    }

    /**
     * Ticket types on the order with their total quantity, in order of first appearance.
     *
     * @return \Illuminate\Support\Collection<int, array{name: string, qty: int, price: float, total: float, color: string}>
     */
    public static function ticketTypes(Order $order): \Illuminate\Support\Collection
    {
        return $order->items
            // ticket_name is stored as "<event name> - <ticket>"; the list already shows the event, so keep just the ticket.
            ->groupBy(function ($item) {
                $name = trim((string) $item->ticket_name);
                $prefix = trim((string) $item->event?->name).' - ';
                if ($prefix !== ' - ' && str_starts_with($name, $prefix)) {
                    $name = trim(substr($name, strlen($prefix)));
                }

                return $name;
            })
            ->reject(fn ($group, $name) => $name === '')
            ->map(function ($group, $name) {
                $color = (string) $group->first()->eventTicket?->color;

                return [
                    'name' => (string) $name,
                    'qty' => (int) $group->sum(fn ($item) => max(1, (int) $item->quantity)),
                    'price' => (float) $group->first()->ticket_price,
                    'total' => (float) $group->sum(fn ($item) => (float) $item->line_total),
                    // The ticket's own colour from the event setup; only a plain #rrggbb is ever put into a style attribute.
                    'color' => preg_match('/^#[0-9a-fA-F]{6}$/', $color) ? $color : '#9a9a94',
                ];
            })
            ->values();
    }

    /** Number of different ticket names on the order. */
    public static function ticketTypeCount(Order $order): int
    {
        return $order->items->pluck('ticket_name')->map(fn ($name) => trim((string) $name))->filter()->unique()->count();
    }

    public const TYPE_LABELS = ['admission' => 'Admission', 'accommodation' => 'Accommodation', 'mixed' => 'Mixed'];

    /**
     * Admission, accommodation or mixed, from the order's actual items. Older items carry no category stamp: they follow the
     * category of their ticket (a ticket that is not accommodation, or no ticket at all, counts as admission).
     */
    public static function type(Order $order): ?string
    {
        if ($order->items->isEmpty()) {
            return null;
        }
        $acc = $order->items->filter(fn ($item) => $item->isAccommodation())->count();

        return $acc === 0 ? 'admission' : ($acc === $order->items->count() ? 'accommodation' : 'mixed');
    }

    public static function typeLabel(?string $type): string
    {
        return self::TYPE_LABELS[$type] ?? '';
    }

    /**
     * Accommodation lines of the order, one per accommodation ticket and stay, for the order screens and exports.
     *
     * @return Collection<int, array{name: string, units: int, stay: ?array, price: float, total: float, guests: ?string}>
     */
    public static function stays(Order $order): Collection
    {
        return $order->items->filter(fn ($item) => $item->isAccommodation())
            ->groupBy(fn ($item) => (int) $item->event_ticket_id.'|'.(int) $item->accommodation_period_id)
            ->map(function ($group) {
                $first = $group->first();
                $stay = $first->stay();
                $name = (string) ($stay['accommodation_name'] ?? '');
                if ($name === '') {
                    $name = trim((string) $first->ticket_name);
                    $prefix = trim((string) $first->event?->name).' - ';
                    if ($prefix !== ' - ' && str_starts_with($name, $prefix)) {
                        $name = trim(substr($name, strlen($prefix)));
                    }
                }

                return [
                    'name' => $name,
                    'units' => (int) $group->sum(fn ($item) => max(1, (int) $item->quantity)),
                    'stay' => $stay,
                    'price' => (float) $first->ticket_price,
                    'total' => (float) $group->sum(fn ($item) => (float) $item->line_total),
                    'guests' => $stay ? \App\Models\EventTicket::formatGuests($stay['minimum_guests'] ?? null, $stay['maximum_guests'] ?? null) : null,
                ];
            })->values();
    }

    /** One line of text per stay (exports). */
    public static function staysText(Order $order): string
    {
        return self::stays($order)->map(function ($s) {
            if (! $s['stay']) {
                return $s['units'].' × '.$s['name'].' (no stay recorded)';
            }
            $in = \Illuminate\Support\Carbon::parse($s['stay']['check_in_at'])->timezone(config('app.timezone'));
            $out = \Illuminate\Support\Carbon::parse($s['stay']['check_out_at'])->timezone(config('app.timezone'));

            return $s['units'].' × '.$s['name'].' — '.$s['stay']['period_name'].' ('.$in->format('Y-m-d H:i').' → '.$out->format('Y-m-d H:i').')';
        })->implode('; ');
    }
}
