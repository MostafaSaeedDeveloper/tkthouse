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
        $type = $validated['event_type'] ?? Event::TYPE_STANDARD;
        unset($validated['event_type']);
        if ($type === Event::TYPE_ACCOMMODATION && in_array($validated['status'], ['active', 'sold_out'], true)) {
            throw ValidationException::withMessages(['status' => 'Save a new accommodation listing as Draft first: set up periods, unit types, units and rates, then open sales from Accommodation setup.']);
        }

        $created = null;
        DB::transaction(function () use ($request, $validated, $type, &$created) {
            $coverImage = $request->file('cover_image') ? $this->storePublicImage($request->file('cover_image'), 'uploads/events') : null;
            $eventBanner = $request->file('event_banner') ? $this->storePublicImage($request->file('event_banner'), 'uploads/events/banners') : null;
            $venueMap = $request->file('venue_map') ? $this->storePublicImage($request->file('venue_map'), 'uploads/events/maps') : null;
            $event = new Event(array_merge($validated, [
                'cover_image' => $coverImage,
                'event_banner' => $eventBanner,
                'venue_map' => $venueMap,
            ]));
            $event->forceFill(['event_type' => $type])->save();
            $created = $event;

            if ($type === Event::TYPE_STANDARD) { // accommodation listings sell units, never admission tickets
                $newTickets = array_map(fn ($t) => array_diff_key($t, ['id' => 1]), array_values($validated['tickets'] ?? []));
                app(EventTicketSync::class)->sync($event, $newTickets);
            }
            $this->syncFees($event, $validated['fees'] ?? []);
            $this->syncImages($event, $request);
            $this->syncLineups($event, $validated['lineups'] ?? [], $request);

            activity('events')->performedOn($event)->causedBy(auth()->user())->log('Event created');
        });

        if ($type === Event::TYPE_ACCOMMODATION && $created && auth()->user()?->can('accommodation.manage')) {
            return redirect()->route('admin.accommodation.setup', $created)->with('success', 'Accommodation listing created as a draft. Next: stay periods, unit types, units and rates.');
        }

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
        $type = $validated['event_type'] ?? $event->event_type ?? Event::TYPE_STANDARD;
        unset($validated['event_type']);
        $this->guardTypeAndStatus($event, $type, $validated['status']);

        $ticketResult = null;
        DB::transaction(function () use ($request, $validated, $event, $type, &$ticketResult) {
            if ($request->hasFile('cover_image')) {
                $validated['cover_image'] = $this->storePublicImage($request->file('cover_image'), 'uploads/events');
            }

            if ($request->hasFile('event_banner')) {
                $validated['event_banner'] = $this->storePublicImage($request->file('event_banner'), 'uploads/events/banners');
            }

            if ($request->hasFile('venue_map')) {
                $validated['venue_map'] = $this->storePublicImage($request->file('venue_map'), 'uploads/events/maps');
            }

            $event->fill($validated)->forceFill(['event_type' => $type])->save();
            // Ticket types are synced by id, never deleted and recreated; only explicitly removed ones go (or are hidden when they have sales).
            if ($type === Event::TYPE_STANDARD) {
                $ticketResult = app(EventTicketSync::class)->sync($event, array_values($validated['tickets'] ?? []), $validated['removed_ticket_ids'] ?? []);
            }
            $this->syncFees($event, $validated['fees'] ?? [], true);
            $this->syncLineups($event, $validated['lineups'] ?? [], $request, true);

            if ($request->boolean('replace_gallery')) {
                $event->images()->delete();
            }
            $this->syncImages($event, $request);

            activity('events')->performedOn($event)->causedBy(auth()->user())->withProperties(['tickets' => $ticketResult])->log('Event updated');
        });

        $redirect = redirect()->route('admin.events.index')->with('success', 'Event updated successfully.');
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
     * The type of an event that already sold anything (or holds stay data) cannot change: tickets, orders, units and reservations keep
     * their original meaning. An accommodation listing goes on sale only when its setup is complete, and a listing prepared from an
     * existing event (After Hours) only through the reviewed cutover.
     */
    private function guardTypeAndStatus(Event $event, string $type, string $status): void
    {
        $current = $event->event_type ?: Event::TYPE_STANDARD;
        if ($type !== $current) {
            $sold = DB::table('order_items')->where('event_id', $event->id)->exists() || DB::table('tickets')->where('event_id', $event->id)->exists();
            $stay = $event->stayUnitTypes()->exists() || $event->stayReservations()->exists();
            if ($sold || $stay || $event->setup_key || $event->linkedStays()->exists()) {
                throw ValidationException::withMessages(['event_type' => 'The event type cannot change: this event already has orders, tickets or accommodation data. Create a new event instead.']);
            }
        }
        if ($type !== Event::TYPE_ACCOMMODATION || ! in_array($status, ['active', 'sold_out'], true) || in_array($event->status, ['active', 'sold_out'], true)) {
            return;
        }
        if ($event->setup_key) {
            throw ValidationException::withMessages(['status' => 'This listing was prepared from '.($event->sourceEvent?->name ?? 'another event').'. It goes live only through Accommodation → Setup & review → Activate.']);
        }
        $ready = app(\App\Services\Accommodation\StaySetup::class)->readiness($event);
        if ($ready['blocking'] !== []) {
            throw ValidationException::withMessages(['status' => 'Not ready to open sales: '.implode(' ', $ready['blocking'])]);
        }
    }

    private function normalizeEventPayload(array $validated): array
    {
        $validated['description'] = $validated['description'] ?? '';
        $validated['slug'] = Str::slug((string) ($validated['slug'] ?? ''));
        if (($validated['event_type'] ?? null) === Event::TYPE_ACCOMMODATION) {
            $validated['event_time'] = ($validated['event_time'] ?? null) ?: '00:00:00'; // stays use per-period check-in/out times
            $validated['timezone'] = $validated['timezone'] ?? config('accommodation.default_timezone');
        } else {
            unset($validated['timezone'], $validated['booking_terms']);
        }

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
            'event_type' => ['nullable', 'in:standard,accommodation'],
            'event_time' => ['required_unless:event_type,accommodation', 'nullable'],
            'timezone' => ['nullable', 'timezone:all'],
            'booking_terms' => ['nullable', 'string', 'max:10000'],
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
