@extends('admin.master')
@section('title', 'Accommodation setup · '.$event->name)
@include('admin.accommodation._styles')

@section('content')
@php
    $canManage = auth()->user()->can('accommodation.manage');
    $tz = $event->stayTimezone();
    $live = $event->staySalesOpen();
@endphp
<x-admin.page-header title="Accommodation setup" :subtitle="$event->name.' · '.$event->location" :crumbs="['Dashboard' => route('admin.dashboard'), 'Accommodation' => route('admin.accommodation.index'), $event->name]">
    <a href="{{ route('admin.events.edit', $event) }}" class="a-btn a-btn--outline"><i class="fa fa-pen"></i> Listing details</a>
    <a href="{{ route('admin.accommodation.listing.bookings', $event) }}" class="a-btn a-btn--outline"><i class="fa fa-list"></i> Bookings</a>
    @if($event->slug)<a href="{{ route('front.events.show', $event->slug) }}" class="a-btn a-btn--outline" target="_blank" rel="noopener"><i class="fa fa-up-right-from-square"></i> Public page</a>@endif
    @if($event->setup_key && $canManage)<a href="{{ route('admin.accommodation.review', $event) }}" class="a-btn a-btn--primary"><i class="fa fa-list-check"></i> Review &amp; cutover</a>@endif
</x-admin.page-header>
<x-admin.flash />
@if($errors->any())
    <x-admin.alert type="danger"><b>Not saved.</b> @foreach($errors->all() as $e)<div>{{ $e }}</div>@endforeach</x-admin.alert>
@endif

<div class="a-stay-kpis">
    <x-admin.kpi label="Sales" :value="$live ? 'Open' : ($event->stay_sales_paused_at ? 'Paused' : ucfirst(str_replace('_', ' ', $event->status)))" icon="fa-toggle-on" :hint="$live ? 'Bookable now' : 'Not bookable'" />
    <x-admin.kpi label="Time zone" :value="$tz" icon="fa-clock" hint="All times below are local" />
    <x-admin.kpi label="Periods" :value="$readiness['counts']['periods'] ?? 0" icon="fa-calendar" :hint="($readiness['counts']['open_periods'] ?? 0).' open'" />
    <x-admin.kpi label="Active units" :value="$readiness['counts']['units'] ?? 0" icon="fa-campground" :hint="($readiness['counts']['unit_types'] ?? 0).' unit types'" />
    <x-admin.kpi label="Bookable rates" :value="$readiness['counts']['sellable_rates'] ?? 0" icon="fa-tag" />
</div>

<div class="a-stay-grid">
<div class="a-stay-grid">

{{-- 1. Periods --}}
<x-admin.card id="periods" title="1. Stay periods" subtitle="Named fixed windows with explicit local arrival and departure. They may span midnight or the year boundary and may overlap (e.g. Full stay).">
    <fieldset @disabled(! $canManage)>
    <form method="POST" action="{{ route('admin.accommodation.periods', $event) }}" data-a-loading>
        @csrf
        <x-admin.table :compact="true" class="a-stay-table" caption="Stay periods">
            <thead><tr><th>Name</th><th>Arrival date</th><th>Arrival time</th><th>Departure date</th><th>Departure time</th><th>Confirmed</th><th>Sales</th></tr></thead>
            <tbody>
            @php $rows = $periods->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'start_date' => $p->start_date?->format('Y-m-d') ?? $p->localStart()?->format('Y-m-d'), 'start_time' => $p->localStart()?->format('H:i'), 'end_date' => $p->end_date?->format('Y-m-d') ?? $p->localEnd()?->format('Y-m-d'), 'end_time' => $p->localEnd()?->format('H:i'), 'is_confirmed' => $p->is_confirmed, 'sales_status' => $p->sales_status])->all();
                $rows = old('periods', $rows); $rows[] = []; $rows[] = []; @endphp
            @foreach($rows as $i => $p)
                <tr>
                    <td>@if(!empty($p['id']))<input type="hidden" name="periods[{{ $i }}][id]" value="{{ $p['id'] }}">@endif
                        <input class="form-control" name="periods[{{ $i }}][name]" value="{{ $p['name'] ?? '' }}" placeholder="{{ empty($p['id']) ? 'New period, e.g. Night 3' : '' }}" aria-label="Period name"></td>
                    <td><input type="date" class="form-control" name="periods[{{ $i }}][start_date]" value="{{ $p['start_date'] ?? '' }}" aria-label="Arrival date"></td>
                    <td><input type="time" class="form-control a-stay-narrow" name="periods[{{ $i }}][start_time]" value="{{ $p['start_time'] ?? '' }}" aria-label="Arrival time"></td>
                    <td><input type="date" class="form-control" name="periods[{{ $i }}][end_date]" value="{{ $p['end_date'] ?? '' }}" aria-label="Departure date"></td>
                    <td><input type="time" class="form-control a-stay-narrow" name="periods[{{ $i }}][end_time]" value="{{ $p['end_time'] ?? '' }}" aria-label="Departure time"></td>
                    <td><input type="hidden" name="periods[{{ $i }}][is_confirmed]" value="0"><label class="form-check"><input class="form-check-input" type="checkbox" value="1" name="periods[{{ $i }}][is_confirmed]" @checked(!empty($p['is_confirmed']))> <span class="a-sr-only">Confirmed</span></label></td>
                    <td><select class="form-select a-stay-narrow" name="periods[{{ $i }}][sales_status]" aria-label="Sales"><option value="closed" @selected(($p['sales_status'] ?? 'closed') === 'closed')>Closed</option><option value="open" @selected(($p['sales_status'] ?? '') === 'open')>Open</option></select></td>
                </tr>
            @endforeach
            </tbody>
        </x-admin.table>
        <p class="a-hint">Times are local to {{ $tz }}. A period can only be confirmed with both times, and opened only once confirmed. Closing a period stops new bookings; sold stays keep their agreed times and price.</p>
        <button class="a-btn a-btn--primary" type="submit">Save periods</button>
    </form>
    <hr>
    <form method="POST" action="{{ route('admin.accommodation.times', $event) }}" class="a-stay-inline" data-a-loading>
        @csrf
        <x-admin.field label="Common arrival time" for="arrival_time"><input type="time" id="arrival_time" name="arrival_time" class="form-control" required></x-admin.field>
        <x-admin.field label="Common departure time" for="departure_time"><input type="time" id="departure_time" name="departure_time" class="form-control" required></x-admin.field>
        <label class="form-check" style="margin-bottom:8px"><input type="hidden" name="only_missing" value="0"><input class="form-check-input" type="checkbox" name="only_missing" value="1" checked> Only where missing</label>
        <button class="a-btn a-btn--outline" type="submit">Apply to all periods</button>
    </form>
    </fieldset>
</x-admin.card>

{{-- 2. Unit types --}}
<x-admin.card id="types" title="2. Unit types & inventory" subtitle="Each unit type has its guest capacity, per-order limit and its own physical units. Reducing stock never removes a unit that is held or booked.">
    <fieldset @disabled(! $canManage)>
    <form method="POST" action="{{ route('admin.accommodation.types', $event) }}" data-a-loading>
        @csrf
        <x-admin.table :compact="true" class="a-stay-table" caption="Unit types">
            <thead><tr><th>Name</th><th>Guests min</th><th>Guests max</th><th>Max / order</th><th>Status</th><th>Short text</th><th>Terms</th></tr></thead>
            <tbody>
            @php $trows = old('types', $types->map(fn ($t) => $t->only(['id', 'name', 'capacity_min', 'capacity_max', 'max_per_order', 'status', 'short_text', 'booking_terms']))->all()); $trows[] = []; @endphp
            @foreach($trows as $i => $t)
                <tr>
                    <td>@if(!empty($t['id']))<input type="hidden" name="types[{{ $i }}][id]" value="{{ $t['id'] }}">@endif<input class="form-control" name="types[{{ $i }}][name]" value="{{ $t['name'] ?? '' }}" placeholder="{{ empty($t['id']) ? 'New type, e.g. Cabin' : '' }}" aria-label="Unit type name"></td>
                    <td><input type="number" min="1" max="50" class="form-control a-stay-narrow" name="types[{{ $i }}][capacity_min]" value="{{ $t['capacity_min'] ?? '' }}" aria-label="Minimum guests"></td>
                    <td><input type="number" min="1" max="50" class="form-control a-stay-narrow" name="types[{{ $i }}][capacity_max]" value="{{ $t['capacity_max'] ?? '' }}" aria-label="Maximum guests"></td>
                    <td><input type="number" min="1" max="100" class="form-control a-stay-narrow" name="types[{{ $i }}][max_per_order]" value="{{ $t['max_per_order'] ?? '' }}" aria-label="Max per order"></td>
                    <td><select class="form-select" name="types[{{ $i }}][status]" aria-label="Status">@foreach(['draft' => 'Draft', 'on_sale' => 'On sale', 'closed' => 'Closed', 'hidden' => 'Hidden'] as $v => $l)<option value="{{ $v }}" @selected(($t['status'] ?? 'draft') === $v)>{{ $l }}</option>@endforeach</select></td>
                    <td><input class="form-control" name="types[{{ $i }}][short_text]" value="{{ $t['short_text'] ?? '' }}" maxlength="255" aria-label="Short text"></td>
                    <td><input class="form-control" name="types[{{ $i }}][booking_terms]" value="{{ $t['booking_terms'] ?? '' }}" aria-label="Unit terms"></td>
                </tr>
            @endforeach
            </tbody>
        </x-admin.table>
        <button class="a-btn a-btn--primary" type="submit">Save unit types</button>
    </form>

    @foreach($types as $t)
        @php $active = $t->units->where('is_active', true)->count(); @endphp
        <div class="a-card" style="margin-top:14px;padding:14px">
            <div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap">
                <div><b>{{ $t->name }}</b> <span class="a-muted">· {{ $t->capacityLabel() ?? 'capacity not set' }} · {{ $active }} active unit(s)</span>
                    @if($t->inventory_target === null)<x-admin.badge variant="warning">Stock not confirmed</x-admin.badge>@else<x-admin.badge>Confirmed stock {{ $t->inventory_target }}</x-admin.badge>@endif
                </div>
            </div>
            <div class="a-stay-inline" style="margin-top:10px">
                <form method="POST" action="{{ route('admin.accommodation.units.generate', [$event, $t]) }}" class="a-stay-inline" data-a-loading>
                    @csrf
                    <x-admin.field label="Confirmed stock count" for="count-{{ $t->id }}"><input type="number" min="0" max="1000" id="count-{{ $t->id }}" name="count" class="form-control a-stay-narrow" value="{{ $t->inventory_target }}" required></x-admin.field>
                    <x-admin.field label="Code prefix" for="prefix-{{ $t->id }}"><input id="prefix-{{ $t->id }}" name="prefix" class="form-control a-stay-narrow" placeholder="{{ strtoupper(\Illuminate\Support\Str::slug($t->name, '')) }}"></x-admin.field>
                    <button class="a-btn a-btn--outline" type="submit">Create / adjust units</button>
                </form>
                <details>
                    <summary class="a-btn a-btn--ghost">Import real unit codes</summary>
                    <form method="POST" action="{{ route('admin.accommodation.units.import', [$event, $t]) }}" style="margin-top:8px" data-a-loading>
                        @csrf
                        <textarea name="codes" class="form-control" rows="3" placeholder="One code per line, e.g. HUT-A1" aria-label="Unit codes"></textarea>
                        <button class="a-btn a-btn--outline a-btn--sm" type="submit" style="margin-top:6px">Import codes</button>
                    </form>
                </details>
            </div>
            @if($t->units->isNotEmpty())
                <div class="a-stay-units" aria-label="{{ $t->name }} units">
                    @foreach($t->units as $u)
                        <span class="a-stay-unit {{ $u->is_active ? '' : 'is-off' }} {{ $busyUnitIds->has($u->id) ? 'is-busy' : '' }}" title="{{ $busyUnitIds->has($u->id) ? 'Held or booked' : ($u->is_active ? 'Free' : 'Inactive') }}">{{ $u->code }}</span>
                    @endforeach
                </div>
            @endif
        </div>
    @endforeach
    </fieldset>
</x-admin.card>

{{-- 3. Rates --}}
<x-admin.card id="rates" title="3. Rates" subtitle="Total price per unit for the whole period (not per guest). Empty = not available, never free. Suggested values from the old listing are not bookable until confirmed.">
    @if($types->isEmpty() || $periods->isEmpty())
        <x-admin.empty title="Add periods and unit types first" icon="fa-table" />
    @else
    <fieldset @disabled(! $canManage)>
    <form method="POST" action="{{ route('admin.accommodation.rates', $event) }}" data-a-loading>
        @csrf
        <x-admin.table :compact="true" class="a-stay-matrix" caption="Rate per unit per period">
            <thead><tr><th>Unit type</th>@foreach($periods as $p)<th>{{ $p->name }}<div class="a-muted" style="font-weight:500;font-size:12px">{{ $p->shortRangeLabel() }}</div></th>@endforeach</tr></thead>
            <tbody>
            @foreach($types as $t)
                <tr>
                    <th scope="row">{{ $t->name }}
                        @foreach($sourcePrices->get($t->id, collect()) as $m)<div class="a-muted" style="font-weight:500;font-size:12px">Old product #{{ $m->source_event_ticket_id }}: {{ number_format((float) $m->sourceTicket->price, 0) }} EGP (reference only)</div>@endforeach
                    </th>
                    @foreach($periods as $p)
                        @php $r = $rates->get($t->id)?->get($p->id); @endphp
                        <td><div class="a-stay-cell">
                            <input type="number" step="0.01" min="0" class="form-control {{ $r?->is_suggested ? 'is-suggested' : '' }}" name="rates[{{ $t->id }}][{{ $p->id }}][amount]" value="{{ $r?->amount !== null ? rtrim(rtrim(number_format((float) $r->amount, 2, '.', ''), '0'), '.') : '' }}" placeholder="Not available" aria-label="{{ $t->name }} · {{ $p->name }} price (EGP)">
                            <label class="form-check" style="margin:0"><input type="hidden" name="rates[{{ $t->id }}][{{ $p->id }}][enabled]" value="0"><input class="form-check-input" type="checkbox" value="1" name="rates[{{ $t->id }}][{{ $p->id }}][enabled]" @checked($r?->is_enabled)> <small>Bookable</small></label>
                            @if($r?->is_suggested)<label class="form-check" style="margin:0"><input class="form-check-input" type="checkbox" value="1" name="rates[{{ $t->id }}][{{ $p->id }}][confirm]"> <small>Confirm suggested value</small></label>@endif
                        </div></td>
                    @endforeach
                </tr>
            @endforeach
            </tbody>
        </x-admin.table>
        <button class="a-btn a-btn--primary" type="submit">Save rates</button>
    </form>
    </fieldset>
    @endif
</x-admin.card>
</div>

<div class="a-stay-grid">
    <x-admin.card title="Readiness" :subtitle="$readiness['ready'] ? 'Everything needed to sell is in place.' : 'Sales stay closed until these are done.'">
        <ul class="a-stay-check">
            @forelse($readiness['blocking'] as $b)<li><i class="fa fa-circle-xmark" aria-hidden="true"></i><span>{{ $b }}</span></li>@empty<li><i class="fa fa-circle-check" aria-hidden="true"></i><span>No blocking items.</span></li>@endforelse
            @foreach($readiness['warnings'] as $w)<li><i class="fa fa-triangle-exclamation" aria-hidden="true"></i><span>{{ $w }}</span></li>@endforeach
        </ul>
        @if($canManage)
            <div class="a-stay-actions" style="margin-top:14px">
                @if($event->setup_key)
                    <a class="a-btn a-btn--primary" href="{{ route('admin.accommodation.review', $event) }}">Go to review &amp; cutover</a>
                @elseif($event->status !== 'active')
                    <form method="POST" action="{{ route('admin.accommodation.sales', $event) }}" data-a-confirm="Open sales? The booking page becomes bookable for every open period." data-a-confirm-title="Open sales" data-a-confirm-ok="Open sales">@csrf<input type="hidden" name="action" value="open"><button class="a-btn a-btn--primary" @disabled(! $readiness['ready'])>Open sales</button></form>
                @endif
                @if($event->status === 'active' && ! $event->stay_sales_paused_at)
                    <form method="POST" action="{{ route('admin.accommodation.sales', $event) }}" data-a-confirm="Pause new stay sales now? Confirmed bookings, vouchers and history stay as they are." data-a-confirm-title="Pause sales" data-a-confirm-ok="Pause">@csrf<input type="hidden" name="action" value="pause"><button class="a-btn a-btn--outline">Pause sales</button></form>
                @elseif($event->status === 'active' && $event->stay_sales_paused_at && $legacyOpen !== [])
                    <p class="a-hint">The old After Hours accommodation products are on sale again, so stays can only reopen through a fresh activation (Review &amp; cutover, needs the accommodation.cutover permission).</p>
                @elseif($event->status === 'active' && $event->stay_sales_paused_at)
                    <form method="POST" action="{{ route('admin.accommodation.sales', $event) }}">@csrf<input type="hidden" name="action" value="resume"><button class="a-btn a-btn--primary" @disabled(! $readiness['ready'])>Resume sales</button></form>
                @endif
            </div>
        @endif
    </x-admin.card>

    <x-admin.card title="Guest preview" subtitle="What the booking page offers per period (published periods and on-sale types only are bookable).">
        <div class="a-stay-preview">
            @forelse($preview as $row)
                <div><b>{{ $row['period']->name }}</b> <span class="a-muted" style="font-size:13px">{{ $row['period']->dateRangeLabel() }}</span> @unless($row['published'])<x-admin.badge>Not published</x-admin.badge>@endunless</div>
                @foreach($row['types'] as $c)
                    @php $ok = $row['published'] && $c['type']->status === 'on_sale' && $c['rate']?->isSellable(); @endphp
                    <div class="a-stay-preview__card {{ $ok ? '' : 'is-off' }}">
                        <span>{{ $c['type']->name }} <small class="a-muted">{{ $c['type']->capacityLabel() }}</small></span>
                        <span>@if($c['rate']?->isSellable()){{ number_format((float) $c['rate']->amount, 0) }} EGP @else <span class="a-muted">No rate</span> @endif · {{ $c['free'] > 0 ? $c['free'].' free' : 'Fully booked' }}</span>
                    </div>
                @endforeach
            @empty
                <p class="a-muted">No periods yet.</p>
            @endforelse
        </div>
    </x-admin.card>

    <x-admin.card title="Recent changes">
        <ul class="a-stay-timeline">
            @forelse($activity as $a)<li><b>{{ str_replace('_', ' ', $a->action) }}</b><small>{{ $a->created_at?->format('j M Y, g:i A') }} · {{ $a->actor?->name ?? 'system' }}</small></li>@empty<li class="a-muted">Nothing yet.</li>@endforelse
        </ul>
    </x-admin.card>
</div>
</div>
@endsection
