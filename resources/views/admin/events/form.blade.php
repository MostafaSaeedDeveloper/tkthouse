@php
    $lineupRows = old('lineups', isset($event) ? $event->lineups->map(fn($lineup) => [
        'artist_name' => $lineup->artist_name,
        'instagram' => $lineup->instagram,
        'performance_time' => $lineup->performance_time,
        'performance_date' => $lineup->performance_date?->format('Y-m-d'),
        'image' => $lineup->image,
        'sort_order' => $lineup->sort_order,
        '_existing_image_url' => $lineup->image_url,
    ])->toArray() : []);
    // After a failed validation old() only has what the browser posted (existing_image, no image / preview url): keep the saved image.
    $lineupRows = array_map(function ($row) {
        $row['image'] = $row['image'] ?? ($row['existing_image'] ?? null);
        if (empty($row['_existing_image_url']) && ! empty($row['image'])) {
            $row['_existing_image_url'] = (new \App\Models\EventLineup(['image' => $row['image']]))->image_url;
        }

        return $row;
    }, $lineupRows);

    $ticketSync = app(\App\Services\Events\EventTicketSync::class);
    $ticketRows = old('tickets', isset($event) ? $event->tickets->map(fn($ticket) => [
        'id' => $ticket->id,
        'sold' => $ticketSync->usage($event, $ticket)['total'],
        'name' => $ticket->name,
        'price' => $ticket->price,
        'discount_type' => $ticket->discount_type,
        'discount_value' => $ticket->discount_value,
        'discount_starts_at' => $ticket->discount_starts_at?->format('Y-m-d\TH:i'),
        'discount_ends_at' => $ticket->discount_ends_at?->format('Y-m-d\TH:i'),
        'status' => $ticket->status,
        'color' => $ticket->color,
        'label' => $ticket->label,
        'description' => $ticket->description,
        'max_per_order' => $ticket->max_per_order,
        'is_couple' => (bool) $ticket->is_couple,
        'gender' => $ticket->gender,
    ])->toArray() : [['status' => 'active', 'color' => '#0d6efd', 'max_per_order' => 10, 'is_couple' => false]]);

    if (empty($ticketRows)) {
        $ticketRows = [['status' => 'active', 'color' => '#0d6efd', 'max_per_order' => 10, 'is_couple' => false]];
    }

    $feeRows = old('fees', isset($event) ? $event->fees->map(fn($fee) => [
        'name' => $fee->name,
        'fee_type' => $fee->fee_type,
        'value' => $fee->value,
        'description' => $fee->description,
    ])->toArray() : [['fee_type' => 'percentage']]);

    if (empty($feeRows)) {
        $feeRows = [['fee_type' => 'percentage']];
    }

    $eventType = old('event_type', $event->event_type ?? request('type', \App\Models\Event::TYPE_STANDARD));
    // The type is fixed once anything was sold or any stay data exists (the server re-checks on save).
    $typeLocked = isset($event) && ($event->setup_key || \Illuminate\Support\Facades\DB::table('order_items')->where('event_id', $event->id)->exists()
        || \Illuminate\Support\Facades\DB::table('tickets')->where('event_id', $event->id)->exists() || $event->stayUnitTypes()->exists());
@endphp

<nav class="a-ev-jump" aria-label="Jump to section">
    <a href="#ev-basic">Basics</a><a href="#ev-sale">Availability</a><a href="#ev-media">Media</a><a href="#ev-content">Content</a><a href="#ev-tickets" data-ev-only="standard">Tickets</a><a href="#ev-fees">Fees</a><a href="#ev-lineup" data-ev-only="standard">Lineup</a>
</nav>

<x-admin.form-section id="ev-type" title="Event type" description="Standard events sell admission tickets. Accommodation listings sell stays (huts, tents…) for fixed periods." :cols="1">
    <div class="a-ev-types" role="radiogroup" aria-label="Event type" data-ev-type-picker>
        @foreach([\App\Models\Event::TYPE_STANDARD => ['Standard event', 'Admission tickets, guest list and scanner, exactly as today.', 'fa-ticket'], \App\Models\Event::TYPE_ACCOMMODATION => ['Accommodation', 'Fixed stay periods, unit types, physical units and a rate per unit per period.', 'fa-campground']] as $value => [$label, $text, $icon])
            <label class="a-ev-type {{ $typeLocked && $eventType !== $value ? 'is-locked' : '' }}">
                <input type="radio" name="event_type" value="{{ $value }}" @checked($eventType === $value) @disabled($typeLocked && $eventType !== $value)>
                <span class="a-ev-type__icon"><i class="fa {{ $icon }}"></i></span>
                <span><b>{{ $label }}</b><small>{{ $text }}</small></span>
            </label>
        @endforeach
    </div>
    @if($typeLocked)<p class="a-hint" style="margin:6px 0 0">The type cannot change: this event already has orders, tickets or accommodation data.</p>@endif
    @error('event_type')<div class="a-error" role="alert">{{ $message }}</div>@enderror
    @if(isset($event) && $event->isAccommodation())
        <x-admin.alert type="info" style="margin-top:10px">Periods, unit types, units and rates live in <a href="{{ route('admin.accommodation.setup', $event) }}">Accommodation setup</a>.</x-admin.alert>
    @endif
</x-admin.form-section>

<x-admin.form-section id="ev-basic" title="Basic information" description="Name, schedule and where the event takes place." :cols="2">
    <x-admin.field label="Event Name" for="event_name" name="name" required class="is-full">
        <input name="name" id="event_name" class="form-control" value="{{ old('name', $event->name ?? '') }}" required>
    </x-admin.field>
    <x-admin.field label="Start Date" for="event_date" name="event_date" required>
        <input type="text" name="event_date" id="event_date" class="form-control js-flatpickr" value="{{ old('event_date', isset($event) ? $event->event_date?->format('Y-m-d') : '') }}" data-date-format="Y-m-d" required>
    </x-admin.field>
    <x-admin.field label="End Date" for="end_date" name="end_date" hint="Optional, for multi-day events.">
        <input type="text" name="end_date" id="end_date" class="form-control js-flatpickr" value="{{ old('end_date', isset($event) ? $event->end_date?->format('Y-m-d') : '') }}" data-date-format="Y-m-d">
    </x-admin.field>
    <x-admin.field label="Time" for="event_time" name="event_time" required data-ev-only="standard">
        <input type="time" name="event_time" id="event_time" class="form-control" value="{{ old('event_time', $event->event_time ?? '') }}" required>
    </x-admin.field>
    <x-admin.field label="Time zone" for="event_timezone" name="timezone" hint="Check-in and check-out times are entered and shown in this zone." data-ev-only="accommodation">
        <select name="timezone" id="event_timezone" class="form-select">
            @foreach(array_unique([old('timezone', $event->timezone ?? config('accommodation.default_timezone')), 'Africa/Cairo', 'UTC']) as $tz)
                <option value="{{ $tz }}" @selected(old('timezone', $event->timezone ?? config('accommodation.default_timezone')) === $tz)>{{ $tz }}</option>
            @endforeach
        </select>
    </x-admin.field>
    <x-admin.field label="Location" for="event_location" name="location" required>
        <input name="location" id="event_location" class="form-control" value="{{ old('location', $event->location ?? '') }}" required>
    </x-admin.field>
    <x-admin.field label="Slug" for="event_slug" name="slug" hint="Leave empty to generate it from the event name.">
        <input name="slug" id="event_slug" class="form-control" value="{{ old('slug', $event->slug ?? '') }}" placeholder="auto-generated-from-name" pattern="[a-z0-9]+(-[a-z0-9]+)*" title="Lowercase letters, numbers and single hyphens">
        <span class="a-hint" id="slug-preview" aria-live="polite"></span>
    </x-admin.field>
    <x-admin.field label="Map URL (Optional)" for="event_map_url" name="map_url">
        <input type="url" name="map_url" id="event_map_url" class="form-control" placeholder="https://maps.google.com/…" value="{{ old('map_url', $event->map_url ?? '') }}">
    </x-admin.field>
    <x-admin.field label="Map Embed Code (Optional)" for="event_map_embed" name="map_embed" class="is-full">
        <textarea name="map_embed" id="event_map_embed" class="form-control" rows="4" placeholder='<iframe src="https://www.google.com/maps/embed?pb=..." ...></iframe>'>{{ old('map_embed', $event->map_embed ?? '') }}</textarea>
    </x-admin.field>
</x-admin.form-section>

 <x-admin.form-section id="ev-terms" class="a-ev-block" title="Booking terms" description="Shown on the booking page and voucher, and saved with every reservation as it was when booked." :cols="1" data-ev-only="accommodation">
    <x-admin.field label="Booking terms (optional)" for="booking_terms" name="booking_terms">
        <textarea name="booking_terms" id="booking_terms" class="form-control" rows="4" placeholder="e.g. Check-in requires the booking contact's ID. Quiet hours after 2 AM.">{{ old('booking_terms', $event->booking_terms ?? '') }}</textarea>
    </x-admin.field>
</x-admin.form-section>

<x-admin.form-section id="ev-sale" class="a-ev-block" title="Availability & checkout" description="Control whether the event is on sale and how customers pay." :cols="2">
    <x-admin.field label="Status" for="event_status" name="status">
        <select name="status" id="event_status" class="form-select" @if(isset($event) && $event->isArchived()) data-archived="1" disabled @endif>
            <option value="active" @selected(old('status', $event->status ?? 'active') === 'active')>Active</option>
            <option value="inactive" @selected(old('status', $event->status ?? '') === 'inactive')>Inactive</option>
            <option value="draft" @selected(old('status', $event->status ?? '') === 'draft')>Draft</option>
            <option value="sold_out" @selected(old('status', $event->status ?? '') === 'sold_out')>Sold Out</option>
            @if(isset($event) && $event->isArchived())<option value="archived" selected>Archived (use Restore to change)</option>@endif
        </select>
    </x-admin.field>
    <x-admin.field label="Checkout Flow" for="event_checkout_flow" name="requires_booking_approval">
        <select name="requires_booking_approval" id="event_checkout_flow" class="form-select">
            <option value="1" @selected((int) old('requires_booking_approval', $event->requires_booking_approval ?? 1) === 1)>Require admin approval before payment</option>
            <option value="0" @selected((int) old('requires_booking_approval', $event->requires_booking_approval ?? 1) === 0)>Allow direct payment at checkout</option>
        </select>
    </x-admin.field>
</x-admin.form-section>

<x-admin.form-section id="ev-media" class="a-ev-block" title="Media" description="Cover, home page banner, venue map and gallery images." :cols="1">
    <div class="a-ev-media">
        <x-admin.field label="Event Image (Optional)" for="cover_image" name="cover_image" hint="Upload an image to be shown as the event cover.">
            <input type="file" name="cover_image" id="cover_image" class="form-control" accept="image/*">
        </x-admin.field>
        <div>
            <span class="form-label">Image Preview</span>
            <div class="a-ev-preview">
                <img id="cover-image-preview" data-has-existing="{{ isset($event) && $event->cover_image ? 1 : 0 }}" src="{{ isset($event) ? ($event->cover_image_url ?? '') : '' }}" alt="Event cover preview" class="{{ isset($event) && $event->cover_image ? '' : 'd-none' }}">
                <div id="cover-image-placeholder" class="{{ isset($event) && $event->cover_image ? 'd-none' : '' }}">No image selected.</div>
            </div>
        </div>
    </div>

    <div class="a-ev-media">
        <x-admin.field label="Event Banner (Optional)" for="event_banner" name="event_banner" hint="Upload a banner image to appear in the home page slider.">
            <input type="file" name="event_banner" id="event_banner" class="form-control" accept="image/*">
        </x-admin.field>
        <div>
            <span class="form-label">Banner Preview</span>
            <div class="a-ev-preview">
                <img id="event-banner-preview" data-has-existing="{{ isset($event) && $event->event_banner ? 1 : 0 }}" src="{{ isset($event) ? ($event->event_banner_url ?? '') : '' }}" alt="Event banner preview" class="{{ isset($event) && $event->event_banner ? '' : 'd-none' }}">
                <div id="event-banner-placeholder" class="{{ isset($event) && $event->event_banner ? 'd-none' : '' }}">No banner selected.</div>
            </div>
        </div>
    </div>

    <div class="a-ev-media">
        <x-admin.field label="Venue Map Image (Optional)" for="venue_map" name="venue_map" hint="Upload a venue map image to show before House Rules on the event page.">
            <input type="file" name="venue_map" id="venue_map" class="form-control" accept="image/*">
        </x-admin.field>
        <div>
            <span class="form-label">Venue Map Preview</span>
            <div class="a-ev-preview">
                <img id="venue-map-preview" data-has-existing="{{ isset($event) && $event->venue_map ? 1 : 0 }}" src="{{ isset($event) ? ($event->venue_map_url ?? '') : '' }}" alt="Venue map preview" class="{{ isset($event) && $event->venue_map ? '' : 'd-none' }}">
                <div id="venue-map-placeholder" class="{{ isset($event) && $event->venue_map ? 'd-none' : '' }}">No venue map selected.</div>
            </div>
        </div>
    </div>

    <x-admin.field label="Gallery Images (Optional, Multiple)" for="gallery_images" name="gallery_images">
        <input type="file" name="gallery_images[]" id="gallery_images" class="form-control" multiple>
    </x-admin.field>

    @if(isset($event) && $event->images->count())
        <div>
            <div class="a-hint">Current Images: {{ $event->images->count() }}</div>
            <div class="form-check">
                <input class="form-check-input" type="checkbox" value="1" name="replace_gallery" id="replace_gallery">
                <label class="form-check-label" for="replace_gallery">Replace gallery images</label>
            </div>
        </div>
    @endif
</x-admin.form-section>

<x-admin.form-section id="ev-content" class="a-ev-block" title="Content" description="Shown to attendees on the event page." :cols="1">
    <x-admin.field label="Description (Optional)" for="event_description" name="description" hint="You can leave this empty if you don't need a description.">
        <textarea name="description" id="event_description" class="form-control js-ckeditor-description" rows="3" placeholder="Add event details for attendees...">{{ old('description', $event->description ?? '') }}</textarea>
    </x-admin.field>
    <x-admin.field label="House Rules" for="event_house_rules" name="house_rules">
        <textarea name="house_rules" id="event_house_rules" class="form-control" rows="3">{{ old('house_rules', $event->house_rules ?? '') }}</textarea>
    </x-admin.field>
</x-admin.form-section>

{{-- Ticket types: fully dynamic, add as many as needed --}}
<div class="a-ev-block" id="ev-tickets" data-ev-only="standard">
    <div class="a-ev-section-head">
        <div>
            <h3>Ticket Types</h3>
            <p class="a-ev-block__desc">Add as many ticket types as you need, each with its own price, availability and limits.</p>
        </div>
        <button type="button" class="a-btn a-btn--outline a-btn--sm" id="add-ticket-row"><i class="fa fa-plus"></i> Add Ticket Type</button>
    </div>
    <div class="a-ev-rows" id="ticket-rows" data-next-index="{{ count($ticketRows) }}">
        @foreach($ticketRows as $index => $ticket)
            <div class="a-ev-row a-ev-row--ticket ticket-row" data-ticket-id="{{ $ticket['id'] ?? '' }}" data-sold="{{ $ticket['sold'] ?? 0 }}">
                @if(!empty($ticket['id']))<input type="hidden" name="tickets[{{ $index }}][id]" value="{{ $ticket['id'] }}">@endif
                <div class="a-field a-ev-span-2"><label class="form-label" for="tickets-{{ $index }}-name">Ticket Name</label><input class="form-control" id="tickets-{{ $index }}-name" name="tickets[{{ $index }}][name]" value="{{ $ticket['name'] ?? '' }}"></div>
                <div class="a-field"><label class="form-label" for="tickets-{{ $index }}-price">Price (EGP)</label><input type="number" step="0.01" min="0" class="form-control" id="tickets-{{ $index }}-price" name="tickets[{{ $index }}][price]" value="{{ $ticket['price'] ?? '' }}"></div>
                <div class="a-field"><label class="form-label" for="tickets-{{ $index }}-status">Status</label><select class="form-select" id="tickets-{{ $index }}-status" name="tickets[{{ $index }}][status]"><option value="active" @selected(($ticket['status'] ?? 'active') === 'active')>Active</option><option value="inactive" @selected(($ticket['status'] ?? '') === 'inactive')>Inactive</option><option value="sold_out" @selected(($ticket['status'] ?? '') === 'sold_out')>Sold Out</option><option value="hidden" @selected(($ticket['status'] ?? '') === 'hidden')>Hidden</option></select></div>
                <div class="a-field"><label class="form-label" for="tickets-{{ $index }}-color">Color</label><input type="color" class="form-control form-control-color w-100" id="tickets-{{ $index }}-color" name="tickets[{{ $index }}][color]" value="{{ $ticket['color'] ?? '#0d6efd' }}"></div>
                <div class="a-field"><label class="form-label" for="tickets-{{ $index }}-max">Max per order</label><input type="number" min="1" max="100" class="form-control" id="tickets-{{ $index }}-max" name="tickets[{{ $index }}][max_per_order]" value="{{ $ticket['max_per_order'] ?? 10 }}"></div>
                <div class="a-field a-ev-span-6 a-ev-discount">
                    <span class="form-label">Timed discount <span class="a-hint">(optional — shows the old price crossed out with a countdown)</span></span>
                    <div class="a-ev-discount__grid" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:12px">
                        <div><label class="form-label" for="tickets-{{ $index }}-dtype">Type</label><select class="form-select" id="tickets-{{ $index }}-dtype" name="tickets[{{ $index }}][discount_type]"><option value="">No discount</option><option value="percent" @selected(($ticket['discount_type'] ?? '') === 'percent')>Percent (%)</option><option value="fixed" @selected(($ticket['discount_type'] ?? '') === 'fixed')>Fixed amount (EGP)</option></select></div>
                        <div><label class="form-label" for="tickets-{{ $index }}-dvalue">Value</label><input type="number" step="0.01" min="0" class="form-control" id="tickets-{{ $index }}-dvalue" name="tickets[{{ $index }}][discount_value]" value="{{ $ticket['discount_value'] ?? '' }}"></div>
                        <div><label class="form-label" for="tickets-{{ $index }}-dstart">Starts (optional)</label><input type="datetime-local" class="form-control" id="tickets-{{ $index }}-dstart" name="tickets[{{ $index }}][discount_starts_at]" value="{{ $ticket['discount_starts_at'] ?? '' }}"></div>
                        <div><label class="form-label" for="tickets-{{ $index }}-dend">Ends</label><input type="datetime-local" class="form-control" id="tickets-{{ $index }}-dend" name="tickets[{{ $index }}][discount_ends_at]" value="{{ $ticket['discount_ends_at'] ?? '' }}"></div>
                    </div>
                </div>
                <div class="a-field a-ev-span-2"><label class="form-label" for="tickets-{{ $index }}-label">Label</label><input class="form-control" id="tickets-{{ $index }}-label" name="tickets[{{ $index }}][label]" value="{{ $ticket['label'] ?? '' }}"></div>
                <div class="a-field a-ev-span-2"><label class="form-label" for="tickets-{{ $index }}-description">Description</label><input class="form-control" id="tickets-{{ $index }}-description" name="tickets[{{ $index }}][description]" value="{{ $ticket['description'] ?? '' }}"></div>
                <div class="a-field">
                    <span class="form-label">Couple ticket</span>
                    <div class="form-check">
                        <input type="hidden" name="tickets[{{ $index }}][is_couple]" value="0">
                        <input class="form-check-input" type="checkbox" value="1" name="tickets[{{ $index }}][is_couple]" id="ticket-couple-{{ $index }}" @checked((bool) ($ticket['is_couple'] ?? false))>
                        <label class="form-check-label" for="ticket-couple-{{ $index }}">Couples only <span class="a-hint">(sold as 2, max 2 per order)</span></label>
                    </div>
                </div>
                <div class="a-field">
                    <label class="form-label" for="tickets-{{ $index }}-gender">Gender</label>
                    <select class="form-select ticket-gender" id="tickets-{{ $index }}-gender" name="tickets[{{ $index }}][gender]" @disabled((bool) ($ticket['is_couple'] ?? false))>
                        <option value="">Buyer chooses</option>
                        <option value="male" @selected(($ticket['gender'] ?? '') === 'male')>Male only</option>
                        <option value="female" @selected(($ticket['gender'] ?? '') === 'female')>Female only</option>
                    </select>
                </div>
                <div class="a-ev-row__tools a-ev-span-6"><span class="a-ev-handle" title="Drag to reorder" aria-label="Drag to reorder" role="img"><svg width="14" height="18" viewBox="0 0 14 18" fill="currentColor" aria-hidden="true"><circle cx="3.5" cy="3" r="1.6"/><circle cx="10.5" cy="3" r="1.6"/><circle cx="3.5" cy="9" r="1.6"/><circle cx="10.5" cy="9" r="1.6"/><circle cx="3.5" cy="15" r="1.6"/><circle cx="10.5" cy="15" r="1.6"/></svg></span><button type="button" class="a-btn a-btn--ghost a-btn--sm move-row" data-dir="-1" aria-label="Move ticket type up"><i class="fa fa-arrow-up"></i></button><button type="button" class="a-btn a-btn--ghost a-btn--sm move-row" data-dir="1" aria-label="Move ticket type down"><i class="fa fa-arrow-down"></i></button><button type="button" class="a-btn a-btn--danger a-btn--sm remove-row" aria-label="Remove ticket type"><i class="fa fa-trash"></i> Remove</button></div>
            </div>
        @endforeach
    </div>
    <div class="a-ev-add-bottom"><button type="button" class="a-btn a-btn--outline a-btn--sm" id="add-ticket-row-bottom"><i class="fa fa-plus"></i> Add Ticket Type</button></div>
    <div id="removed-tickets"></div>
</div>

<div class="a-ev-block" id="ev-fees">
    <div class="a-ev-section-head">
        <div>
            <h3>Event Fees</h3>
            <p class="a-ev-block__desc">Optional service fees added at checkout, as a percentage or a fixed amount.</p>
        </div>
        <button type="button" class="a-btn a-btn--outline a-btn--sm" id="add-fee-row"><i class="fa fa-plus"></i> Add Fee</button>
    </div>
    <div class="a-ev-rows" id="fee-rows" data-next-index="{{ count($feeRows) }}">
        @foreach($feeRows as $index => $fee)
            <div class="a-ev-row a-ev-row--fee fee-row">
                <div class="a-field"><label class="form-label" for="fees-{{ $index }}-name">Fee Name</label><input class="form-control" id="fees-{{ $index }}-name" name="fees[{{ $index }}][name]" value="{{ $fee['name'] ?? '' }}"></div>
                <div class="a-field"><label class="form-label" for="fees-{{ $index }}-type">Fee Type</label><select class="form-select" data-fee-type id="fees-{{ $index }}-type" name="fees[{{ $index }}][fee_type]"><option value="percentage" @selected(($fee['fee_type'] ?? 'percentage') === 'percentage')>Percentage (%)</option><option value="fixed" @selected(($fee['fee_type'] ?? '') === 'fixed')>Fixed Amount</option></select></div>
                <div class="a-field"><label class="form-label" for="fees-{{ $index }}-value">Value</label><input type="number" step="0.01" min="0" class="form-control" data-fee-value id="fees-{{ $index }}-value" name="fees[{{ $index }}][value]" value="{{ $fee['value'] ?? '' }}"></div>
                <div class="a-field"><label class="form-label" for="fees-{{ $index }}-description">Description</label><input class="form-control" id="fees-{{ $index }}-description" name="fees[{{ $index }}][description]" value="{{ $fee['description'] ?? '' }}"></div>
                <div class="a-ev-row__tools"><button type="button" class="a-btn a-btn--danger a-btn--sm remove-row" aria-label="Remove fee"><i class="fa fa-trash"></i> Remove</button></div>
            </div>
        @endforeach
    </div>
</div>

<div class="a-ev-block" id="ev-lineup" data-ev-only="standard">
    <div class="a-ev-section-head">
        <div>
            <h3>Lineup Artists</h3>
            <p class="a-ev-block__desc">Performers shown on the event page. Drag the handle beside each artist to reorder.</p>
        </div>
        <button type="button" class="a-btn a-btn--outline a-btn--sm" id="add-lineup-row"><i class="fa fa-plus"></i> Add Artist</button>
    </div>
    <div class="a-ev-rows" id="lineup-rows" data-next-index="{{ count($lineupRows) }}">
        @foreach($lineupRows as $index => $lineup)
            <div class="a-ev-row a-ev-row--lineup lineup-row">
                <div class="a-field a-ev-span-3">
                    <label class="form-label" for="lineups-{{ $index }}-artist">Artist Name</label>
                    <input class="form-control" id="lineups-{{ $index }}-artist" name="lineups[{{ $index }}][artist_name]" value="{{ $lineup['artist_name'] ?? '' }}" placeholder="DJ / Artist name">
                </div>
                <div class="a-field a-ev-span-3">
                    <label class="form-label" for="lineups-{{ $index }}-instagram">Instagram Handle</label>
                    <div class="input-group">
                        <span class="input-group-text">@</span>
                        <input class="form-control" id="lineups-{{ $index }}-instagram" name="lineups[{{ $index }}][instagram]" value="{{ ltrim($lineup['instagram'] ?? '', '@') }}" placeholder="username">
                    </div>
                </div>
                <div class="a-field a-ev-span-3">
                    <label class="form-label" for="lineups-{{ $index }}-time">Performance Time</label>
                    <input class="form-control" id="lineups-{{ $index }}-time" name="lineups[{{ $index }}][performance_time]" value="{{ $lineup['performance_time'] ?? '' }}" placeholder="e.g. 10:00 PM">
                </div>
                <div class="a-field a-ev-span-3">
                    <label class="form-label" for="lineups-{{ $index }}-date">Performance Date</label>
                    <input type="text" class="form-control js-flatpickr" id="lineups-{{ $index }}-date" name="lineups[{{ $index }}][performance_date]" value="{{ $lineup['performance_date'] ?? '' }}" data-date-format="Y-m-d" placeholder="YYYY-MM-DD">
                </div>
                <input type="hidden" class="lineup-order" name="lineups[{{ $index }}][sort_order]" value="{{ $lineup['sort_order'] ?? $index }}">
                <div class="a-field a-ev-span-6">
                    <label class="form-label" for="lineup-image-{{ $index }}">Artist Image</label>
                    <input type="hidden" name="lineups[{{ $index }}][existing_image]" value="{{ $lineup['image'] ?? '' }}">
                    <input type="file" class="form-control lineup-image-input" id="lineup-image-{{ $index }}" name="lineup_images[{{ $index }}]" accept="image/*" data-preview-id="lineup-preview-{{ $index }}">
                    @if(!empty($lineup['_existing_image_url']))
                        <img id="lineup-preview-{{ $index }}" src="{{ $lineup['_existing_image_url'] }}" alt="Artist image" class="a-ev-lineup-img">
                    @else
                        <img id="lineup-preview-{{ $index }}" src="" alt="" class="a-ev-lineup-img d-none">
                    @endif
                </div>
                <div class="a-ev-row__tools a-ev-span-6">
                    <span class="a-ev-handle" title="Drag to reorder" aria-label="Drag to reorder" role="img"><svg width="14" height="18" viewBox="0 0 14 18" fill="currentColor" aria-hidden="true"><circle cx="3.5" cy="3" r="1.6"/><circle cx="10.5" cy="3" r="1.6"/><circle cx="3.5" cy="9" r="1.6"/><circle cx="10.5" cy="9" r="1.6"/><circle cx="3.5" cy="15" r="1.6"/><circle cx="10.5" cy="15" r="1.6"/></svg></span>
                    <button type="button" class="a-btn a-btn--ghost a-btn--sm move-row" data-dir="-1" aria-label="Move artist up"><i class="fa fa-arrow-up"></i></button><button type="button" class="a-btn a-btn--ghost a-btn--sm move-row" data-dir="1" aria-label="Move artist down"><i class="fa fa-arrow-down"></i></button><button type="button" class="a-btn a-btn--danger a-btn--sm remove-lineup-row"><i class="fa fa-trash"></i> Remove</button>
                </div>
            </div>
        @endforeach
    </div>
    <div class="a-ev-add-bottom"><button type="button" class="a-btn a-btn--outline a-btn--sm" id="add-lineup-row-bottom"><i class="fa fa-plus"></i> Add Artist</button></div>
</div>

<template id="lineup-row-template">
    <div class="a-ev-row a-ev-row--lineup lineup-row">
        <div class="a-field a-ev-span-3">
            <label class="form-label" for="lineup-__LINEUPINDEX__-artist">Artist Name</label>
            <input class="form-control" id="lineup-__LINEUPINDEX__-artist" name="__LINEUPNAME__[artist_name]" placeholder="DJ / Artist name">
        </div>
        <div class="a-field a-ev-span-3">
            <label class="form-label" for="lineup-__LINEUPINDEX__-instagram">Instagram Handle</label>
            <div class="input-group">
                <span class="input-group-text">@</span>
                <input class="form-control" id="lineup-__LINEUPINDEX__-instagram" name="__LINEUPNAME__[instagram]" placeholder="username">
            </div>
        </div>
        <div class="a-field a-ev-span-3">
            <label class="form-label" for="lineup-__LINEUPINDEX__-time">Performance Time</label>
            <input class="form-control" id="lineup-__LINEUPINDEX__-time" name="__LINEUPNAME__[performance_time]" placeholder="e.g. 10:00 PM">
        </div>
        <div class="a-field a-ev-span-3">
            <label class="form-label" for="lineup-__LINEUPINDEX__-date">Performance Date</label>
            <input type="text" class="form-control js-flatpickr" id="lineup-__LINEUPINDEX__-date" name="__LINEUPNAME__[performance_date]" data-date-format="Y-m-d" placeholder="YYYY-MM-DD">
        </div>
        <input type="hidden" class="lineup-order" name="__LINEUPNAME__[sort_order]" value="__LINEUPINDEX__">
        <div class="a-field a-ev-span-6">
            <label class="form-label" for="lineup-image-__LINEUPINDEX__">Artist Image</label>
            <input type="file" class="form-control lineup-image-input" id="lineup-image-__LINEUPINDEX__" name="lineup_images[__LINEUPINDEX__]" accept="image/*" data-preview-id="lineup-preview-__LINEUPINDEX__">
            <img id="lineup-preview-__LINEUPINDEX__" src="" alt="" class="a-ev-lineup-img d-none">
        </div>
        <div class="a-ev-row__tools a-ev-span-6">
            <span class="a-ev-handle" title="Drag to reorder" aria-label="Drag to reorder" role="img"><svg width="14" height="18" viewBox="0 0 14 18" fill="currentColor" aria-hidden="true"><circle cx="3.5" cy="3" r="1.6"/><circle cx="10.5" cy="3" r="1.6"/><circle cx="3.5" cy="9" r="1.6"/><circle cx="10.5" cy="9" r="1.6"/><circle cx="3.5" cy="15" r="1.6"/><circle cx="10.5" cy="15" r="1.6"/></svg></span>
            <button type="button" class="a-btn a-btn--ghost a-btn--sm move-row" data-dir="-1" aria-label="Move artist up"><i class="fa fa-arrow-up"></i></button><button type="button" class="a-btn a-btn--ghost a-btn--sm move-row" data-dir="1" aria-label="Move artist down"><i class="fa fa-arrow-down"></i></button><button type="button" class="a-btn a-btn--danger a-btn--sm remove-lineup-row"><i class="fa fa-trash"></i> Remove</button>
        </div>
    </div>
</template>

<template id="ticket-row-template">
    <div class="a-ev-row a-ev-row--ticket ticket-row" data-ticket-id="" data-sold="0">
        <div class="a-field a-ev-span-2"><label class="form-label" for="__ID__-name">Ticket Name</label><input class="form-control" id="__ID__-name" name="__NAME__[name]"></div>
        <div class="a-field"><label class="form-label" for="__ID__-price">Price (EGP)</label><input type="number" step="0.01" min="0" class="form-control" id="__ID__-price" name="__NAME__[price]"></div>
        <div class="a-field"><label class="form-label" for="__ID__-status">Status</label><select class="form-select" id="__ID__-status" name="__NAME__[status]"><option value="active">Active</option><option value="inactive">Inactive</option><option value="sold_out">Sold Out</option><option value="hidden">Hidden</option></select></div>
        <div class="a-field"><label class="form-label" for="__ID__-color">Color</label><input type="color" class="form-control form-control-color w-100" id="__ID__-color" name="__NAME__[color]" value="#0d6efd"></div>
        <div class="a-field"><label class="form-label" for="__ID__-max">Max per order</label><input type="number" min="1" max="100" class="form-control" id="__ID__-max" name="__NAME__[max_per_order]" value="10"></div>
                <div class="a-field a-ev-span-6 a-ev-discount">
                    <span class="form-label">Timed discount <span class="a-hint">(optional — shows the old price crossed out with a countdown)</span></span>
                    <div class="a-ev-discount__grid" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:12px">
                        <div><label class="form-label" for="__ID__-dtype">Type</label><select class="form-select" id="__ID__-dtype" name="__NAME__[discount_type]"><option value="">No discount</option><option value="percent">Percent (%)</option><option value="fixed">Fixed amount (EGP)</option></select></div>
                        <div><label class="form-label" for="__ID__-dvalue">Value</label><input type="number" step="0.01" min="0" class="form-control" id="__ID__-dvalue" name="__NAME__[discount_value]" value=""></div>
                        <div><label class="form-label" for="__ID__-dstart">Starts (optional)</label><input type="datetime-local" class="form-control" id="__ID__-dstart" name="__NAME__[discount_starts_at]" value=""></div>
                        <div><label class="form-label" for="__ID__-dend">Ends</label><input type="datetime-local" class="form-control" id="__ID__-dend" name="__NAME__[discount_ends_at]" value=""></div>
                    </div>
                </div>
        <div class="a-field a-ev-span-2"><label class="form-label" for="__ID__-label">Label</label><input class="form-control" id="__ID__-label" name="__NAME__[label]"></div>
        <div class="a-field a-ev-span-2"><label class="form-label" for="__ID__-description">Description</label><input class="form-control" id="__ID__-description" name="__NAME__[description]"></div>
        <div class="a-field">
            <span class="form-label">Couple ticket</span>
            <div class="form-check">
                <input type="hidden" name="__NAME__[is_couple]" value="0">
                <input class="form-check-input" type="checkbox" value="1" name="__NAME__[is_couple]" id="__ID__">
                <label class="form-check-label" for="__ID__">Couples only <span class="a-hint">(sold as 2, max 2 per order)</span></label>
            </div>
        </div>
        <div class="a-field">
            <label class="form-label" for="__ID__-gender">Gender</label>
            <select class="form-select ticket-gender" id="__ID__-gender" name="__NAME__[gender]">
                <option value="">Buyer chooses</option>
                <option value="male">Male only</option>
                <option value="female">Female only</option>
            </select>
        </div>
        <div class="a-ev-row__tools a-ev-span-6"><span class="a-ev-handle" title="Drag to reorder" aria-label="Drag to reorder" role="img"><svg width="14" height="18" viewBox="0 0 14 18" fill="currentColor" aria-hidden="true"><circle cx="3.5" cy="3" r="1.6"/><circle cx="10.5" cy="3" r="1.6"/><circle cx="3.5" cy="9" r="1.6"/><circle cx="10.5" cy="9" r="1.6"/><circle cx="3.5" cy="15" r="1.6"/><circle cx="10.5" cy="15" r="1.6"/></svg></span><button type="button" class="a-btn a-btn--ghost a-btn--sm move-row" data-dir="-1" aria-label="Move ticket type up"><i class="fa fa-arrow-up"></i></button><button type="button" class="a-btn a-btn--ghost a-btn--sm move-row" data-dir="1" aria-label="Move ticket type down"><i class="fa fa-arrow-down"></i></button><button type="button" class="a-btn a-btn--danger a-btn--sm remove-row" aria-label="Remove ticket type"><i class="fa fa-trash"></i> Remove</button></div>
    </div>
</template>

<template id="fee-row-template">
    <div class="a-ev-row a-ev-row--fee fee-row">
        <div class="a-field"><label class="form-label" for="__ID__-name">Fee Name</label><input class="form-control" id="__ID__-name" name="__NAME__[name]"></div>
        <div class="a-field"><label class="form-label" for="__ID__-type">Fee Type</label><select class="form-select" data-fee-type id="__ID__-type" name="__NAME__[fee_type]"><option value="percentage">Percentage (%)</option><option value="fixed">Fixed Amount</option></select></div>
        <div class="a-field"><label class="form-label" for="__ID__-value">Value</label><input type="number" step="0.01" min="0" class="form-control" data-fee-value id="__ID__-value" name="__NAME__[value]"></div>
        <div class="a-field"><label class="form-label" for="__ID__-description">Description</label><input class="form-control" id="__ID__-description" name="__NAME__[description]"></div>
        <div class="a-ev-row__tools"><button type="button" class="a-btn a-btn--danger a-btn--sm remove-row" aria-label="Remove fee"><i class="fa fa-trash"></i> Remove</button></div>
    </div>
</template>

<script>
    // Event type: show only the sections that apply. Hidden standard-only fields are ignored by the server for accommodation listings.
    (function () {
        const picker = document.querySelector('[data-ev-type-picker]');
        if (!picker) return;
        const apply = () => {
            const type = (picker.querySelector('input[name="event_type"]:checked') || {}).value || 'standard';
            document.querySelectorAll('[data-ev-only]').forEach((el) => { el.hidden = el.dataset.evOnly !== type; });
            const time = document.getElementById('event_time');
            if (time) time.required = type === 'standard';
            picker.querySelectorAll('.a-ev-type').forEach((l) => l.classList.toggle('is-on', l.querySelector('input').checked));
        };
        picker.addEventListener('change', apply);
        apply();
    })();

    (() => {
        const addRow = (containerId, templateId, prefix) => {
            const container = document.getElementById(containerId);
            const template = document.getElementById(templateId);
            if (!container || !template) {
                return;
            }

            const nextIndex = Number(container.dataset.nextIndex || 0);
            let html = template.innerHTML.replaceAll('__NAME__', `${prefix}[${nextIndex}]`);
            html = html.replaceAll('__ID__', `${prefix}-${nextIndex}-couple`);
            container.insertAdjacentHTML('beforeend', html);
            container.dataset.nextIndex = String(nextIndex + 1);
            window.TKTDatePicker?.init(container.lastElementChild); // new rows may hold date/time fields
        };

        // A couple pass is one man + one woman, so a fixed gender doesn't apply: lock the select while "Couples only" is ticked.
        document.addEventListener('change', (event) => {
            const box = event.target.closest('input[type="checkbox"][name$="[is_couple]"]');
            const select = box?.closest('.ticket-row')?.querySelector('.ticket-gender');
            if (!select) {
                return;
            }
            select.disabled = box.checked;
            if (box.checked) {
                select.value = '';
            }
        });

        // Both buttons (top and the one under the last ticket) append a ticket at the end; the new one is scrolled to and focused
        ['add-ticket-row', 'add-ticket-row-bottom'].forEach((id) => {
            document.getElementById(id)?.addEventListener('click', () => {
                addRow('ticket-rows', 'ticket-row-template', 'tickets');
                renumber();
                const rows = document.querySelectorAll('#ticket-rows .ticket-row');
                const last = rows[rows.length - 1];
                last?.scrollIntoView({ block: 'center', behavior: 'smooth' });
                last?.querySelector('input[name$="[name]"]')?.focus({ preventScroll: true });
            });
        });

        document.getElementById('add-fee-row')?.addEventListener('click', () => {
            addRow('fee-rows', 'fee-row-template', 'fees');
        });

        document.addEventListener('click', (event) => {
            const btn = event.target.closest('.remove-row');
            if (!btn) {
                return;
            }

            const row = btn.closest('.ticket-row, .fee-row');
            const existingId = row?.dataset?.ticketId;
            if (existingId) {
                // an existing ticket type is only removed because the user said so (explicit marker), never because its row is missing
                const sold = Number(row.dataset.sold || 0);
                if (sold > 0 && !confirm('This ticket type already has ' + sold + ' sale(s). It will be hidden from customers, not deleted; existing orders and tickets stay as they are. Continue?')) return;
                const marker = document.createElement('input');
                marker.type = 'hidden'; marker.name = 'removed_ticket_ids[]'; marker.value = existingId;
                document.getElementById('removed-tickets')?.appendChild(marker);
            }
            row?.remove();
            renumber();
        });

        ['add-lineup-row', 'add-lineup-row-bottom'].forEach((id) => document.getElementById(id)?.addEventListener('click', () => {
            const container = document.getElementById('lineup-rows');
            const template = document.getElementById('lineup-row-template');
            if (!container || !template) return;

            const nextIndex = Number(container.dataset.nextIndex || 0);
            let html = template.innerHTML
                .replaceAll('__LINEUPNAME__', `lineups[${nextIndex}]`)
                .replaceAll('__LINEUPINDEX__', String(nextIndex));
            container.insertAdjacentHTML('beforeend', html);
            container.dataset.nextIndex = String(nextIndex + 1);
            initEventDatePicker(); // the new row's date field gets the same picker
            renumber();
            const rows = container.querySelectorAll('.lineup-row');
            const last = rows[rows.length - 1];
            last?.scrollIntoView({ block: 'center', behavior: 'smooth' });
            last?.querySelector('input[name$="[artist_name]"]')?.focus({ preventScroll: true });
        }));

        document.addEventListener('click', (event) => {
            const btn = event.target.closest('.remove-lineup-row');
            if (!btn) return;
            btn.closest('.lineup-row')?.remove();
            renumber();
        });

        document.addEventListener('change', (event) => {
            const input = event.target.closest('.lineup-image-input');
            if (!input) return;
            const previewId = input.dataset.previewId;
            const preview = previewId ? document.getElementById(previewId) : null;
            if (!preview) return;
            const file = input.files?.[0];
            if (file) {
                preview.src = URL.createObjectURL(file);
                preview.classList.remove('d-none');
            }
        });

        const coverInput = document.getElementById('cover_image');
        const coverPreview = document.getElementById('cover-image-preview');
        const coverPlaceholder = document.getElementById('cover-image-placeholder');

        const bindImagePreview = (input, preview, placeholder) => {
            input?.addEventListener('change', (event) => {
                const file = event.target.files?.[0];

                if (!file) {
                    const hasExistingImage = preview?.dataset.hasExisting === '1';
                    if (!hasExistingImage) {
                        preview?.classList.add('d-none');
                        placeholder?.classList.remove('d-none');
                    }
                    return;
                }

                const objectUrl = URL.createObjectURL(file);
                if (preview) {
                    preview.src = objectUrl;
                    preview.classList.remove('d-none');
                    preview.dataset.hasExisting = '1';
                }
                placeholder?.classList.add('d-none');
            });
        };

        bindImagePreview(coverInput, coverPreview, coverPlaceholder);

        const eventBannerInput = document.getElementById('event_banner');
        const eventBannerPreview = document.getElementById('event-banner-preview');
        const eventBannerPlaceholder = document.getElementById('event-banner-placeholder');
        bindImagePreview(eventBannerInput, eventBannerPreview, eventBannerPlaceholder);

        const venueMapInput = document.getElementById('venue_map');
        const venueMapPreview = document.getElementById('venue-map-preview');
        const venueMapPlaceholder = document.getElementById('venue-map-placeholder');
        bindImagePreview(venueMapInput, venueMapPreview, venueMapPlaceholder);


        const nameInput = document.getElementById('event_name');
        const slugInput = document.getElementById('event_slug');

        const slugify = (value) => value
            .toString()
            .toLowerCase()
            .trim()
            .replace(/[^a-z0-9\s-]/g, '')
            .replace(/\s+/g, '-')
            .replace(/-+/g, '-');

        let slugManuallyEdited = false;

        slugInput?.addEventListener('input', () => {
            slugManuallyEdited = slugInput.value.trim().length > 0;
            slugInput.value = slugify(slugInput.value);
        });

        nameInput?.addEventListener('input', () => {
            if (!slugInput || slugManuallyEdited) {
                return;
            }

            slugInput.value = slugify(nameInput.value);
        });

        const initEventDatePicker = () => {
            if (typeof flatpickr === 'undefined') {
                return;
            }

            const dateInputs = document.querySelectorAll('.js-flatpickr');
            dateInputs.forEach((input) => {
                if (input._flatpickr) {
                    return;
                }

                flatpickr(input, {
                    dateFormat: input.dataset.dateFormat || 'Y-m-d',
                    allowInput: true,
                    clickOpens: true,
                });
            });
        };

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initEventDatePicker);
        } else {
            initEventDatePicker();
        }


        /* ---- helpers added for usability ---- */
        const MAX_IMAGE_BYTES = 2 * 1024 * 1024; // matches the server rule (2 MB)

        // "Ticket 1", "Fee 2"... headings and an empty state, kept in sync when rows are added or removed
        function renumber() {
            [['#ticket-rows', '.ticket-row', 'Ticket'], ['#fee-rows', '.fee-row', 'Fee'], ['#lineup-rows', '.lineup-row', 'Artist']].forEach(([box, row, word]) => {
                const container = document.querySelector(box);
                if (!container) return;
                const rows = container.querySelectorAll(row);
                rows.forEach((el, i) => {
                    let h = el.querySelector(':scope > .a-ev-row__title');
                    if (!h) { h = document.createElement('div'); h.className = 'a-ev-row__title a-ev-span-6'; el.prepend(h); }
                    const sold = Number(el.dataset.sold || 0);
                    let t = h.querySelector(':scope > .a-ev-row__label');
                    if (!t) { t = document.createElement('span'); t.className = 'a-ev-row__label'; h.prepend(t); }
                    t.textContent = word + ' ' + (i + 1) + (sold ? ' · ' + sold + ' sold' : '');
                    const grip = el.querySelector('.a-ev-handle'); // ticket rows: the drag handle sits beside the title
                    if (grip && !h.contains(grip)) h.appendChild(grip);
                });
                let empty = container.parentElement.querySelector('.a-ev-empty');
                if (!rows.length && !empty) {
                    empty = document.createElement('p'); empty.className = 'a-ev-empty a-hint';
                    empty.textContent = box === '#lineup-rows' ? 'No artists yet — add the performers people will see on the event page.' : box === '#fee-rows' ? 'No fees: customers pay the ticket price only.' : 'No ticket types yet — an event needs at least one to sell tickets.';
                    container.after(empty);
                } else if (rows.length && empty) { empty.remove(); }
            });
            enhanceTickets();
        }

        /* Ticket and artist rows are accordions: a compact line that opens into the full form; search + expand/collapse all. */
        const esc = (v) => String(v).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
        const ACC = {
            ticket: {
                box: 'ticket-rows', row: '.ticket-row', noun: 'tickets', empty: 'New ticket (no name yet)', placeholder: 'Search tickets by name…',
                filled: (r) => !!((r.querySelector('[name$="[name]"]')?.value || '').trim() && (r.querySelector('[name$="[price]"]')?.value || '').trim()),
                name: (r) => r.querySelector('[name$="[name]"]')?.value || '',
                summary(row) {
                    const val = (k) => row.querySelector('[name$="[' + k + ']"]');
                    const price = (val('price')?.value || '').trim(), status = val('status');
                    const chips = [];
                    if (status && status.value !== 'active') chips.push('<span class="a-ev-chip a-ev-chip--' + esc(status.value) + '">' + esc(status.selectedOptions[0].textContent) + '</span>');
                    if (row.querySelector('input[type=checkbox][name$="[is_couple]"]')?.checked) chips.push('<span class="a-ev-chip">Couple</span>');
                    if (val('discount_type')?.value) chips.push('<span class="a-ev-chip">Discount</span>');
                    return '<span class="a-ev-tdot" style="background:' + esc(val('color')?.value || '#0d6efd') + '"></span>' + '%NAME%'
                        + '<span class="a-ev-tprice">' + (price ? esc(price) + ' EGP' : '') + '</span>' + chips.join('');
                },
            },
            lineup: {
                box: 'lineup-rows', row: '.lineup-row', noun: 'artists', empty: 'New artist (no name yet)', placeholder: 'Search artists by name…',
                filled: (r) => !!(r.querySelector('[name$="[artist_name]"]')?.value || '').trim(),
                name: (r) => r.querySelector('[name$="[artist_name]"]')?.value || '',
                summary(row) {
                    const val = (k) => (row.querySelector('[name$="[' + k + ']"]')?.value || '').trim();
                    const bits = [val('performance_date'), val('performance_time')].filter(Boolean).join(' · ');
                    const ig = val('instagram').replace(/^@/, '');
                    const img = row.querySelector('.a-ev-lineup-img:not(.d-none)')?.getAttribute('src');
                    return (img ? '<img class="a-ev-tthumb" src="' + esc(img) + '" alt="">' : '') + '%NAME%'
                        + '<span class="a-ev-tprice">' + esc(bits) + '</span>' + (ig ? '<span class="a-ev-chip">@' + esc(ig) + '</span>' : '');
                },
            },
        };
        const accOf = (el) => el?.closest?.('.ticket-row') ? 'ticket' : el?.closest?.('.lineup-row') ? 'lineup' : null;
        const accRender = (kind, row) => {
            const c = ACC[kind], name = c.name(row).trim();
            return c.summary(row).replace('%NAME%', '<strong class="a-ev-tname">' + (name ? esc(name) : '<em>' + c.empty + '</em>') + '</strong>');
        };
        function setCollapsed(row, collapsed) { row.classList.toggle('is-collapsed', collapsed); row.querySelector(':scope > .a-ev-row__title .a-ev-chev')?.setAttribute('aria-expanded', collapsed ? 'false' : 'true'); }
        function refreshSummary(row) {
            const kind = accOf(row), sum = row.querySelector(':scope > .a-ev-row__title .a-ev-tsum');
            if (kind && sum) sum.innerHTML = accRender(kind, row);
        }
        function enhanceTickets() { Object.keys(ACC).forEach(enhanceAccordion); }
        function enhanceAccordion(kind) {
            const c = ACC[kind], box = document.getElementById(c.box);
            if (!box) return;
            box.querySelectorAll(c.row).forEach((row) => {
                const h = row.querySelector(':scope > .a-ev-row__title');
                if (!h) return;
                if (!row.dataset.enh) {
                    row.dataset.enh = '1';
                    const chev = document.createElement('button');
                    chev.type = 'button'; chev.className = 'a-ev-chev'; chev.setAttribute('aria-label', 'Show / hide details'); chev.innerHTML = '<i class="fa fa-chevron-down"></i>';
                    const sum = document.createElement('span'); sum.className = 'a-ev-tsum';
                    h.append(sum);
                    h.prepend(chev);
                    const tools = row.querySelector(':scope > .a-ev-row__tools');
                    if (tools) h.append(tools);
                    setCollapsed(row, c.filled(row));   // saved rows start closed, a brand-new empty one starts open
                }
                refreshSummary(row);
            });
            let bar = document.getElementById(kind + '-toolbar');
            if (!bar) {
                bar = document.createElement('div'); bar.id = kind + '-toolbar'; bar.className = 'a-ev-ttoolbar';
                bar.innerHTML = '<input type="search" class="form-control" data-acc-search="' + kind + '" placeholder="' + c.placeholder + '" autocomplete="off"><span class="a-hint" data-acc-count="' + kind + '"></span>'
                    + '<button type="button" class="a-btn a-btn--ghost a-btn--sm" data-acc-all="open" data-kind="' + kind + '">Expand all</button><button type="button" class="a-btn a-btn--ghost a-btn--sm" data-acc-all="close" data-kind="' + kind + '">Collapse all</button>';
                box.before(bar);
            }
            applyAccFilter(kind);
        }
        function applyAccFilter(kind) {
            const c = ACC[kind];
            const q = (document.querySelector('[data-acc-search="' + kind + '"]')?.value || '').trim().toLowerCase();
            const rows = [...document.querySelectorAll('#' + c.box + ' ' + c.row)];
            let shown = 0;
            rows.forEach((row) => {
                const name = c.name(row).toLowerCase();
                const hit = !q || name.includes(q) || !name;   // an unnamed (new) row is never hidden
                row.hidden = !hit; if (hit) shown++;
            });
            const n = document.querySelector('[data-acc-count="' + kind + '"]');
            if (n) n.textContent = q ? shown + ' of ' + rows.length + ' ' + c.noun : rows.length + ' ' + c.noun;
        }
        document.addEventListener('input', (e) => {
            if (e.target.dataset?.accSearch) return applyAccFilter(e.target.dataset.accSearch);
            const row = e.target.closest?.('.ticket-row, .lineup-row');
            if (row) refreshSummary(row);
        });
        document.addEventListener('change', (e) => {
            const row = e.target.closest?.('.ticket-row, .lineup-row');
            if (row) setTimeout(() => refreshSummary(row), 0); // image preview src is set by another change listener
        });
        document.addEventListener('click', (e) => {
            const all = e.target.closest('[data-acc-all]');
            if (all) { const c = ACC[all.dataset.kind]; document.querySelectorAll('#' + c.box + ' ' + c.row).forEach((r) => setCollapsed(r, all.dataset.accAll === 'close')); return; }
            const h = e.target.closest('.ticket-row > .a-ev-row__title, .lineup-row > .a-ev-row__title');
            if (!h || e.target.closest('.a-ev-row__tools')) return;
            const row = h.parentElement; setCollapsed(row, !row.classList.contains('is-collapsed'));
        });
        // a row that fails browser validation must be visible, not hidden inside a closed accordion
        document.addEventListener('invalid', (e) => { const row = e.target.closest?.('.ticket-row, .lineup-row'); if (row) { setCollapsed(row, false); row.hidden = false; } }, true);
        renumber();

        // Reorder ticket types (position is sent explicitly so the order never depends on field indexes)
        document.addEventListener('click', (e) => {
            const btn = e.target.closest('.move-row');
            if (!btn) return;
            const row = btn.closest('.ticket-row, .lineup-row'), dir = Number(btn.dataset.dir);
            const sib = dir < 0 ? row.previousElementSibling : row.nextElementSibling;
            if (!sib) return;
            dir < 0 ? sib.before(row) : sib.after(row);
            renumber();
        });
        // Drag & drop reordering: a row only becomes draggable while its handle is held, so text fields keep selecting text normally
        [['ticket-rows', '.ticket-row'], ['lineup-rows', '.lineup-row']].forEach(([boxId, rowSel]) => {
            const box = document.getElementById(boxId);
            if (!box) return;
            let dragging = null;
            box.addEventListener('mousedown', (e) => {
                const row = e.target.closest('.a-ev-handle') && e.target.closest(rowSel);
                if (row) row.draggable = true;
            });
            box.addEventListener('dragstart', (e) => {
                const row = e.target.closest?.(rowSel);
                if (!row || !row.draggable) return;
                dragging = row;
                e.dataTransfer.effectAllowed = 'move';
                e.dataTransfer.setData('text/plain', '');
                setTimeout(() => row.classList.add('is-dragging'), 0);
            });
            box.addEventListener('dragover', (e) => {
                if (!dragging) return;
                e.preventDefault();
                const others = [...box.querySelectorAll(rowSel + ':not(.is-dragging)')];
                const next = others.find((r) => { const b = r.getBoundingClientRect(); return e.clientY < b.top + b.height / 2; });
                next ? box.insertBefore(dragging, next) : box.appendChild(dragging);
            });
            box.addEventListener('drop', (e) => e.preventDefault());
            box.addEventListener('dragend', () => {
                if (!dragging) return;
                dragging.classList.remove('is-dragging');
                dragging.draggable = false;
                dragging = null;
                renumber();
            });
        });
        // Artists are saved in the order they appear on the page
        document.getElementById('lineup-rows')?.closest('form')?.addEventListener('submit', () => {
            document.querySelectorAll('#lineup-rows .lineup-row').forEach((row, i) => {
                const order = row.querySelector('input.lineup-order');
                if (order) order.value = i;
            });
        });
        document.querySelector('#ticket-rows')?.closest('form')?.addEventListener('submit', () => {
            document.querySelectorAll('#ticket-rows .ticket-row').forEach((row, i) => {
                const field = row.querySelector('input[name^="tickets["]'); const m = field && field.name.match(/^tickets\[(\d+)\]/);
                if (!m) return;
                let pos = row.querySelector('input[data-position]');
                if (!pos) { pos = document.createElement('input'); pos.type = 'hidden'; pos.dataset.position = '1'; pos.name = 'tickets[' + m[1] + '][position]'; row.appendChild(pos); }
                pos.value = i;
            });
            // PHP drops every form field past max_input_vars (default 1000): ~15 fields per ticket means ~70 tickets and everything after
            // (extra tickets, fees, lineup) silently vanishes. Send the ticket rows as ONE json field instead.
            const form = document.querySelector('#ticket-rows').closest('form');
            const packed = [], fields = [];
            document.querySelectorAll('#ticket-rows .ticket-row').forEach((row) => {
                const data = {};
                row.querySelectorAll('[name^="tickets["]').forEach((el) => {
                    if (el.disabled || ((el.type === 'checkbox' || el.type === 'radio') && !el.checked)) return;
                    const m = el.name.match(/^tickets\[\d+\]\[(\w+)\]$/);
                    if (m) { data[m[1]] = el.value; fields.push(el); }
                });
                packed.push(data);
            });
            let json = form.querySelector('input[name="tickets_json"]');
            if (!json) { json = document.createElement('input'); json.type = 'hidden'; json.name = 'tickets_json'; form.appendChild(json); }
            json.value = JSON.stringify(packed);
            fields.forEach((el) => { el.disabled = true; });
            setTimeout(() => fields.forEach((el) => { el.disabled = false; }), 0);
        });

        // Slug preview (name -> slug auto-fill already exists above; this only shows the resulting address)
        const slugPreview = document.getElementById('slug-preview');
        const showSlug = () => { if (slugPreview && slugInput) { const v = slugInput.value.trim(); slugPreview.textContent = v ? 'Page address: /events/' + v : 'Page address is created from the event name.'; } };
        nameInput?.addEventListener('input', () => setTimeout(showSlug, 0)); slugInput?.addEventListener('input', showSlug); showSlug();

        // End date can never be before the start date
        const startDate = document.getElementById('event_date'), endDate = document.getElementById('end_date');
        const syncEnd = () => { if (endDate?._flatpickr) { endDate._flatpickr.set('minDate', startDate.value || null); } };
        startDate?.addEventListener('change', syncEnd);
        window.addEventListener('load', () => setTimeout(syncEnd, 0));

        // Fee value unit follows the fee type
        document.addEventListener('change', (e) => { if (e.target.matches('[data-fee-type]')) unit(e.target.closest('.fee-row')); });
        function unit(row) {
            if (!row) return;
            const t = row.querySelector('[data-fee-type]')?.value, v = row.querySelector('[data-fee-value]');
            if (v) { v.placeholder = t === 'percentage' ? 'e.g. 5 (%)' : 'e.g. 20 (EGP)'; if (t === 'percentage') v.max = 100; else v.removeAttribute('max'); }
        }
        document.querySelectorAll('.fee-row').forEach(unit);
        document.getElementById('add-fee-row')?.addEventListener('click', () => unit([...document.querySelectorAll('.fee-row')].pop()));

        // Tell about oversized images immediately instead of after the upload
        document.addEventListener('change', (e) => {
            const input = e.target;
            if (!(input instanceof HTMLInputElement) || input.type !== 'file' || !input.files?.length) return;
            const big = [...input.files].filter((f) => f.size > MAX_IMAGE_BYTES);
            let note = input.parentElement.querySelector('.a-ev-filewarn');
            if (big.length) {
                if (!note) { note = document.createElement('div'); note.className = 'a-error a-ev-filewarn'; note.setAttribute('role', 'alert'); input.after(note); }
                note.textContent = big.map((f) => f.name).join(', ') + ' is larger than 2 MB and will be rejected. Choose a smaller image.';
                input.value = '';
            } else if (note) { note.remove(); }
        });

        window.addEventListener('load', initEventDatePicker);

    })();
</script>
