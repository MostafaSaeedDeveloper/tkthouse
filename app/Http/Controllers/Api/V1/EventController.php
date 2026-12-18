<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\EventIndexRequest;
use App\Http\Resources\Api\V1\EventResource;
use App\Http\Resources\Api\V1\EventSummaryResource;
use App\Http\Resources\Api\V1\TicketTypeResource;
use App\Models\Event;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Public event catalogue. Visibility follows the website's public pages (PagesController):
 *  - upcoming = status "active", soonest first; previous = admin-ended events (status "sold_out"), newest first
 *  - inactive and archived events are never returned (the API is stricter than the website for "inactive" by slug)
 *  - ticket types shown are the public ones: active and sold out, active first, then by price
 */
class EventController extends Controller
{
    private const PUBLIC_STATUSES = ['active', Event::ENDED];

    public function index(EventIndexRequest $request): AnonymousResourceCollection
    {
        $when = $request->validated('when') ?? 'upcoming';
        $search = trim((string) $request->validated('q', ''));
        $location = trim((string) $request->validated('location', ''));
        $date = $request->validated('date');
        $perPage = (int) ($request->validated('per_page') ?? config('mobile.per_page', 12));

        $query = Event::query()
            ->where('status', $when === 'previous' ? Event::ENDED : 'active')
            ->with($this->cardRelations())
            ->when($search !== '', function (Builder $q) use ($search) {
                $contains = '%'.$this->escapeLike(mb_strtolower($search)).'%';
                $q->where(fn (Builder $w) => $w->whereRaw('LOWER(name) LIKE ?', [$contains])->orWhereRaw('LOWER(location) LIKE ?', [$contains]));
            })
            ->when($location !== '', fn (Builder $q) => $q->whereRaw('LOWER(location) LIKE ?', ['%'.$this->escapeLike(mb_strtolower($location)).'%']))
            ->when($date, fn (Builder $q) => $q->whereDate('event_date', $date));

        $when === 'previous'
            ? $query->orderByDesc('event_date')->orderByDesc('event_time')->orderByDesc('id')
            : $query->orderBy('event_date')->orderBy('event_time')->orderBy('id');

        return EventSummaryResource::collection($query->paginate($perPage)->withQueryString());
    }

    /** Same rule as the website home page "featured" strip: the next three active events. */
    public function featured(): AnonymousResourceCollection
    {
        $events = Event::query()->where('status', 'active')->with($this->cardRelations())
            ->orderBy('event_date')->orderBy('event_time')->orderBy('id')->take(3)->get();

        return EventSummaryResource::collection($events);
    }

    public function locations(): JsonResponse
    {
        $locations = Event::query()->whereIn('status', self::PUBLIC_STATUSES)
            ->whereNotNull('location')->where('location', '!=', '')
            ->distinct()->orderBy('location')->pluck('location');

        return response()->json(['data' => $locations->values()]);
    }

    public function show(string $slug): EventResource
    {
        $event = $this->findPublic($slug);
        $event->load(['tickets' => $this->publicTickets(), 'images', 'lineups', 'fees']);
        $event->tickets->each->setRelation('event', $event); // availability depends on the event being bookable

        return EventResource::make($event);
    }

    public function ticketTypes(string $slug): AnonymousResourceCollection
    {
        $event = $this->findPublic($slug);
        $tickets = $event->tickets()->reorder()->getQuery()->tap($this->publicTickets())->get()->each->setRelation('event', $event);

        return TicketTypeResource::collection($tickets)->additional(['meta' => ['event_slug' => $event->slug, 'is_bookable' => $event->status === 'active']]);
    }

    private function findPublic(string $slug): Event
    {
        return Event::query()->where('slug', $slug)->whereIn('status', self::PUBLIC_STATUSES)->firstOrFail();
    }

    private function cardRelations(): array
    {
        return ['tickets' => fn ($q) => $q->reorder()->whereIn('status', ['active', 'sold_out'])];
    }

    private function publicTickets(): \Closure
    {
        return fn ($q) => $q->reorder()->whereIn('status', ['active', 'sold_out'])
            ->orderByRaw("CASE WHEN status = 'active' THEN 0 ELSE 1 END")->orderBy('price')->orderBy('id');
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $value);
    }
}
