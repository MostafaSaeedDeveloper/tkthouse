<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Services\Events\EventDuplicator;
use App\Services\Events\EventLifecycle;
use App\Services\Events\EventTicketSync;
use Illuminate\Http\UploadedFile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class EventController extends Controller
{
    public function index(Request $request)
    {
        // Archived events stay in the admin but are out of the way by default: ?archived=only shows just them, ?archived=all shows everything.
        $archived = in_array($request->query('archived'), ['only', 'all'], true) ? $request->query('archived') : '';
        // Agents only ever see active events.
        $agentOnly = (bool) auth()->user()?->hasAnyRole(['agent', 'Order Agent']);
        $events = Event::query()
            ->when($agentOnly, fn ($q) => $q->where('status', 'active'))
            ->when(! $agentOnly && $archived === '', fn ($q) => $q->where('status', '!=', Event::ARCHIVED))
            ->when(! $agentOnly && $archived === 'only', fn ($q) => $q->where('status', Event::ARCHIVED))
            ->latest()->paginate(12)->withQueryString();
        $archivedCount = Event::query()->where('status', Event::ARCHIVED)->count();
        $lifecycle = app(EventLifecycle::class);
        // Which events could be deleted for good (no history at all); the server re-checks inside a transaction on every delete.
        $deletable = $events->getCollection()->mapWithKeys(fn (Event $e) => [$e->id => $lifecycle->dependencies($e)['total'] === 0]);

        return view('admin.events.index', compact('events', 'archived', 'archivedCount', 'deletable'));
    }

    public function create()
    {
        return view('admin.events.create');
    }

    public function store(Request $request)
    {
        $validated = $this->normalizeEventPayload($this->validateEvent($request));

        DB::transaction(function () use ($request, $validated) {
            $coverImage = $request->file('cover_image') ? $this->storePublicImage($request->file('cover_image'), 'uploads/events') : null;
            $eventBanner = $request->file('event_banner') ? $this->storePublicImage($request->file('event_banner'), 'uploads/events/banners') : null;
            $venueMap = $request->file('venue_map') ? $this->storePublicImage($request->file('venue_map'), 'uploads/events/maps') : null;
            $event = Event::create(array_merge($validated, [
                'cover_image' => $coverImage,
                'event_banner' => $eventBanner,
                'venue_map' => $venueMap,
            ]));

            $newTickets = array_map(fn ($t) => array_diff_key($t, ['id' => 1]), array_values($validated['tickets'] ?? []));
            $this->syncAccommodation($event, $validated, $newTickets, fn (array $rows) => app(EventTicketSync::class)->sync($event, $rows), $request, [Event::TYPE_STANDARD, false]);
            $this->syncFees($event, $validated['fees'] ?? []);
            $this->syncImages($event, $request);
            $this->syncLineups($event, $validated['lineups'] ?? [], $request);

            activity('events')->performedOn($event)->causedBy(auth()->user())->log('Event created');
        });

        return redirect()->route('admin.events.index')->with('success', 'Event created successfully.');
    }

    public function show(Event $event)
    {
        $event->load(['tickets', 'fees', 'images', 'lineups']);
        $dependencies = app(EventLifecycle::class)->dependencies($event);

        return view('admin.events.show', compact('event', 'dependencies'));
    }

    public function edit(Event $event)
    {
        $event->load(['tickets', 'fees', 'images', 'lineups']);

        return view('admin.events.edit', compact('event'));
    }

    public function update(Request $request, Event $event)
    {
        if ($event->isArchived()) {
            $request->merge(['status' => Event::ARCHIVED]); // the status of an archived event only changes through Restore
        }
        $validated = $this->normalizeEventPayload($this->validateEvent($request, $event));

        $ticketResult = null;
        $previous = [$event->event_type ?: Event::TYPE_STANDARD, (bool) $event->accommodation_selector_enabled];
        DB::transaction(function () use ($request, $validated, $event, &$ticketResult, $previous) {
            if ($request->hasFile('cover_image')) {
                $validated['cover_image'] = $this->storePublicImage($request->file('cover_image'), 'uploads/events');
            }

            if ($request->hasFile('event_banner')) {
                $validated['event_banner'] = $this->storePublicImage($request->file('event_banner'), 'uploads/events/banners');
            }

            if ($request->hasFile('venue_map')) {
                $validated['venue_map'] = $this->storePublicImage($request->file('venue_map'), 'uploads/events/maps');
            }

            $event->update($validated);
            // Ticket types are synced by id, never deleted and recreated; only explicitly removed ones go (or are hidden when they have sales).
            $ticketResult = $this->syncAccommodation($event, $validated, array_values($validated['tickets'] ?? []), fn (array $rows) => app(EventTicketSync::class)->sync($event, $rows, $validated['removed_ticket_ids'] ?? []), $request, $previous);
            $this->syncFees($event, $validated['fees'] ?? [], true);
            $this->syncLineups($event, $validated['lineups'] ?? [], $request, true);

            if ($request->boolean('replace_gallery')) {
                $event->images()->delete();
            }
            $this->syncImages($event, $request);

            activity('events')->performedOn($event)->causedBy(auth()->user())->withProperties(['tickets' => $ticketResult])->log('Event updated');
        });

        $redirect = redirect()->route('admin.events.index')->with('success', 'Event updated successfully.');
        if ($event->fresh()->isAccommodation()) {
            // Accommodation work is usually done in several passes: stay on the editor so the readiness notes are visible.
            $redirect = redirect()->route('admin.events.edit', $event)->with('success', 'Event updated successfully.');
        }
        if (! empty($ticketResult['deactivated_periods'])) {
            $redirect->with('warning', 'These stay periods already have bookings, so they were switched off instead of removed: '.implode(', ', $ticketResult['deactivated_periods']).'.');
        }
        if (! empty($ticketResult['hidden'])) {
            $redirect->with('warning', 'These ticket types already have sales, so they were hidden instead of deleted: '.implode(', ', $ticketResult['hidden']).'. Their orders, tickets and QR codes are unchanged.');
        }

        return $redirect;
    }

    public function destroy(Event $event)
    {
        try {
            app(EventLifecycle::class)->delete($event, auth()->user());
        } catch (ValidationException $e) {
            return back()->with('error', $e->errors()['event'][0] ?? 'This event cannot be deleted.');
        }

        return redirect()->route('admin.events.index')->with('success', 'Event deleted permanently.');
    }

    public function duplicate(Event $event)
    {
        $copy = app(EventDuplicator::class)->duplicate($event, auth()->user());

        return redirect()->route('admin.events.edit', $copy)->with('success', 'Duplicated as "'.$copy->name.'". It is a draft (off sale): set the date, review the tickets and set it to Active when it is ready.');
    }

    public function archive(Event $event)
    {
        app(EventLifecycle::class)->archive($event, auth()->user());

        return redirect()->route('admin.events.index')->with('success', '"'.$event->name.'" was archived. It is off sale and hidden from the public site; its orders, tickets, payments and check-ins are untouched.');
    }

    public function restore(Event $event)
    {
        $result = app(EventLifecycle::class)->restore($event, auth()->user());
        $redirect = redirect()->route('admin.events.index', ['archived' => 'all'])->with('success', '"'.$event->name.'" was restored as '.str_replace('_', ' ', $result['restored_to']).'.');
        if ($result['issues'] !== []) {
            $redirect->with('warning', 'It was not put back on sale because: '.implode(' ', $result['issues']).' Fix this and set the status to Active when it is ready.');
        }

        return $redirect;
    }

    /**
     * Event type, stay periods, ticket types and per-stay prices, in that order and inside the caller's transaction.
     * Turning the stay selector on is refused until the readiness checks pass; switching back to a standard event is refused while
     * stay bookings are live. Nothing accommodation-related is deleted by either change.
     */
    private function syncAccommodation(Event $event, array $validated, array $ticketRows, \Closure $syncTickets, Request $request, array $previous): array
    {
        $config = app(\App\Services\Accommodation\AccommodationConfigSync::class);
        [$previousType, $wasEnabled] = $previous;
        $type = $validated['event_type'] ?? $previousType;

        if ($type === Event::TYPE_STANDARD && $previousType === Event::TYPE_ACCOMMODATION && $config->hasLiveStayBookings($event)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['event_type' => 'This event has accommodation bookings for specific stays, so it stays an Accommodation event. Its stays and bookings are kept as they are.']);
        }

        $periodKeys = [];
        $deactivated = [];
        if (is_string($json = $request->input('accommodation_periods_json')) && $json !== '') {
            $payload = json_decode($json, true);
            if (! is_array($payload)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['accommodation_periods_json' => 'The stay periods could not be read. Reload the page and try again.']);
            }
            ['keys' => $periodKeys, 'deactivated' => $deactivated] = $config->syncPeriods($event, $payload);
        }

        foreach ($ticketRows as $i => &$row) {
            $row['_key'] = (string) $i;
            if (($row['minimum_guests'] ?? '') !== '' && ($row['maximum_guests'] ?? '') !== '' && (int) $row['maximum_guests'] < (int) $row['minimum_guests']) {
                throw \Illuminate\Validation\ValidationException::withMessages(["tickets.$i.maximum_guests" => ($row['name'] ?? 'Ticket').': maximum guests must be at least the minimum.']);
            }
        }
        unset($row);

        $result = $syncTickets($ticketRows);

        foreach ($ticketRows as $i => $row) {
            $ticketId = $result['ids'][(string) $i] ?? null;
            if (! $ticketId || ! isset($row['accommodation_rates']) || ($row['ticket_category'] ?? null) !== \App\Models\EventTicket::ACCOMMODATION) {
                continue; // an admission ticket's stored rates are left untouched, never discarded
            }
            $rates = json_decode((string) $row['accommodation_rates'], true);
            if (is_array($rates)) {
                $config->syncRates(\App\Models\EventTicket::findOrFail($ticketId), $rates, $periodKeys, "tickets.$i.accommodation_rates");
            }
        }

        $enable = $type === Event::TYPE_ACCOMMODATION && $request->boolean('accommodation_selector_enabled', $wasEnabled);
        $event->forceFill(['event_type' => $type, 'accommodation_selector_enabled' => $enable])->save();

        if ($enable && ! $wasEnabled) {
            $readiness = app(\App\Services\Accommodation\AccommodationReadiness::class)->check($event->fresh());
            if (! $readiness['ready']) {
                throw \Illuminate\Validation\ValidationException::withMessages(['accommodation_selector_enabled' => 'The accommodation selector can be switched on once the setup is complete: '.implode(' ', $readiness['blocking'] ?: ['Complete the accommodation tickets.'])]);
            }
        }

        return $result + ['deactivated_periods' => $deactivated];
    }

    private function normalizeEventPayload(array $validated): array
    {
        $validated['description'] = $validated['description'] ?? '';
        $validated['slug'] = Str::slug((string) ($validated['slug'] ?? ''));

        if ($validated['slug'] === '') {
            $validated['slug'] = null;
        }

        return $validated;
    }

    /**
     * The form always renders one empty ticket row and one empty fee row. A row the user never touched is not a row: drop it before
     * validation, otherwise saving an event without fees (or tickets) fails with "name is required when fees is present".
     * Keys are preserved because lineup image uploads are matched by index.
     */
    private function dropUntouchedRows(Request $request): void
    {
        // The form sends ticket rows as one json field so large events do not hit PHP's max_input_vars limit.
        if (is_string($json = $request->input('tickets_json'))) {
            $decoded = json_decode($json, true);
            if (is_array($decoded)) {
                $request->merge(['tickets' => array_values(array_filter($decoded, 'is_array'))]);
            }
        }
        $blank = fn ($row, array $keys) => collect($keys)->every(fn ($k) => trim((string) data_get($row, $k, '')) === '');
        $rules = [
            'tickets' => ['name', 'price', 'label', 'description'],
            'fees' => ['name', 'value', 'description'],
            'lineups' => ['artist_name', 'instagram', 'performance_time', 'performance_date'],
        ];
        $merge = [];
        foreach ($rules as $field => $keys) {
            if (is_array($rows = $request->input($field))) {
                $merge[$field] = array_filter($rows, fn ($row) => ! (is_array($row) && trim((string) ($row['id'] ?? '')) === '' && $blank($row, $keys)));
            }
        }
        $request->merge($merge);
    }

    private function validateEvent(Request $request, ?Event $event = null): array
    {
        $this->dropUntouchedRows($request);
        $coverRule = ['nullable', 'image', 'max:2048'];

        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['nullable', 'string', 'max:255', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('events', 'slug')->ignore($event?->id)],
            'event_date' => ['required', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:event_date'],
            'event_time' => ['required'],
            'location' => ['required', 'string', 'max:255'],
            'map_url' => ['nullable', 'url'],
            'map_embed' => ['nullable', 'string'],
            'description' => ['nullable', 'string'],
            'house_rules' => ['nullable', 'string'],
            'status' => ['required', $event?->isArchived() ? 'in:archived' : 'in:active,inactive,draft,sold_out'],
            'requires_booking_approval' => ['required', 'boolean'],
            'cover_image' => $coverRule,
            'event_banner' => $coverRule,
            'venue_map' => $coverRule,
            'gallery_images.*' => ['nullable', 'image', 'max:2048'],
            'tickets' => ['nullable', 'array'],
            'tickets.*.id' => ['nullable', 'integer', 'min:1'],
            'tickets.*.position' => ['nullable', 'integer', 'min:0'],
            'removed_ticket_ids' => ['nullable', 'array'],
            'removed_ticket_ids.*' => ['integer', 'min:1'],
            'tickets.*.name' => ['required_with:tickets', 'string', 'max:255'],
            'tickets.*.price' => ['required_with:tickets', 'numeric', 'min:0'],
            'tickets.*.discount_type' => ['nullable', 'in:percent,fixed'],
            'tickets.*.discount_value' => ['nullable', 'required_with:tickets.*.discount_type', 'numeric', 'gt:0'],
            'tickets.*.discount_starts_at' => ['nullable', 'date'],
            'tickets.*.discount_ends_at' => ['nullable', 'required_with:tickets.*.discount_type', 'date'],
            'tickets.*.status' => ['required_with:tickets', 'in:active,inactive,sold_out,hidden'],
            'tickets.*.color' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'tickets.*.label' => ['nullable', 'string', 'max:255'],
            'tickets.*.description' => ['nullable', 'string'],
            'tickets.*.max_per_order' => ['nullable', 'integer', 'min:1', 'max:100'],
            'tickets.*.is_couple' => ['nullable', 'boolean'],
            'tickets.*.gender' => ['nullable', 'in:male,female'],
            'tickets.*.ticket_category' => ['nullable', 'in:admission,accommodation'],
            'tickets.*.minimum_guests' => ['nullable', 'integer', 'min:1', 'max:50'],
            'tickets.*.maximum_guests' => ['nullable', 'integer', 'min:1', 'max:50'],
            'tickets.*.accommodation_inventory' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'tickets.*.legacy_commitments' => ['nullable', 'in:all_periods,excluded'],
            'tickets.*.accommodation_rates' => ['nullable', 'string', 'max:20000'],
            'event_type' => ['nullable', 'in:standard,accommodation'],
            'accommodation_selector_enabled' => ['nullable', 'boolean'],
            'accommodation_periods_json' => ['nullable', 'string', 'max:50000'],
            'fees' => ['nullable', 'array'],
            'fees.*.name' => ['required_with:fees', 'string', 'max:255'],
            'fees.*.fee_type' => ['required_with:fees', 'in:percentage,fixed'],
            'fees.*.value' => ['required_with:fees', 'numeric', 'min:0'],
            'fees.*.description' => ['nullable', 'string'],
            'lineups' => ['nullable', 'array'],
            'lineups.*.artist_name' => ['required_with:lineups', 'string', 'max:255'],
            'lineups.*.instagram' => ['nullable', 'string', 'max:255'],
            'lineups.*.performance_time' => ['nullable', 'string', 'max:100'],
            'lineups.*.performance_date' => ['nullable', 'date'],
            'lineups.*.sort_order' => ['nullable', 'integer', 'min:0'],
            'lineups.*.existing_image' => ['nullable', 'string', 'max:500'],
            'lineup_images.*' => ['nullable', 'image', 'max:2048'],
        ]);
    }

    private function syncFees(Event $event, array $fees, bool $replace = false): void
    {
        if ($replace) {
            $event->fees()->delete();
        }

        foreach ($fees as $fee) {
            if (! empty($fee['name'])) {
                $event->fees()->create($fee);
            }
        }
    }

    private function syncLineups(Event $event, array $lineups, Request $request, bool $replace = false): void
    {
        if ($replace) {
            $event->lineups()->delete();
        }

        $uploadedImages = $request->file('lineup_images') ?? [];

        foreach ($lineups as $index => $lineup) {
            if (empty($lineup['artist_name'])) {
                continue;
            }

            if (isset($uploadedImages[$index]) && $uploadedImages[$index] instanceof \Illuminate\Http\UploadedFile) {
                $imagePath = $this->storePublicImage($uploadedImages[$index], 'uploads/events/lineup');
            } else {
                $imagePath = $lineup['existing_image'] ?? null;
            }

            $event->lineups()->create([
                'artist_name' => $lineup['artist_name'],
                'instagram' => $lineup['instagram'] ?? null,
                'performance_time' => $lineup['performance_time'] ?? null,
                'performance_date' => $lineup['performance_date'] ?? null,
                'image' => $imagePath ?: null,
                'sort_order' => (int) ($lineup['sort_order'] ?? $index),
            ]);
        }
    }

    private function syncImages(Event $event, Request $request): void
    {
        if (! $request->hasFile('gallery_images')) {
            return;
        }

        foreach ($request->file('gallery_images') as $image) {
            $event->images()->create(['path' => $this->storePublicImage($image, 'uploads/events/gallery')]);
        }
    }

    private function storePublicImage(UploadedFile $file, string $directory): string
    {
        $targetDirectory = public_path($directory);
        File::ensureDirectoryExists($targetDirectory);

        $filename = $file->hashName();
        $file->move($targetDirectory, $filename);

        return trim($directory, '/').'/'.$filename;
    }
}
