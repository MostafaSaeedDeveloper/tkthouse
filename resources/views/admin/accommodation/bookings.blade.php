@extends('admin.master')
@section('title', 'Stay bookings')
@include('admin.accommodation._styles')

@section('content')
<x-admin.page-header title="Stay bookings" :subtitle="$event ? $event->name : 'All accommodation listings'" :crumbs="['Dashboard' => route('admin.dashboard'), 'Accommodation' => route('admin.accommodation.index'), 'Bookings']">
    @if($event)<a href="{{ route('admin.accommodation.setup', $event) }}" class="a-btn a-btn--outline">Setup</a>@endif
    <a href="{{ $event ? route('admin.accommodation.listing.export', [$event] + request()->query()) : route('admin.accommodation.export', request()->query()) }}" class="a-btn a-btn--outline"><i class="fa fa-file-csv"></i> Export CSV</a>
</x-admin.page-header>
<x-admin.flash />

@if($totals)
<div class="a-stay-kpis">
    <x-admin.kpi label="Units booked" :value="$totals['units_booked']" icon="fa-campground" :hint="$totals['legacy_units'].' from earlier After Hours sales'" />
    <x-admin.kpi label="Checked in now" :value="$totals['checked_in']" icon="fa-door-open" :hint="$totals['checked_out'].' checked out'" />
    <x-admin.kpi label="Held (unpaid)" :value="$totals['held']" icon="fa-hourglass-half" />
    <x-admin.kpi label="Needs review" :value="$totals['conflicts']" icon="fa-triangle-exclamation" hint="Paid, no unit" />
    <x-admin.kpi label="Stay revenue (new checkout)" :value="number_format($totals['revenue_new'], 0).' EGP'" icon="fa-coins" hint="Accommodation only; not in attendee counts" />
</div>
@endif

<x-admin.filters :action="$event ? route('admin.accommodation.listing.bookings', $event) : route('admin.accommodation.bookings')">
    @unless($event)
        <x-admin.field label="Listing" for="f-listing"><select id="f-listing" class="form-select" onchange="if(this.value) location.href=this.value"><option value="">All listings</option>@foreach($listings as $l)<option value="{{ route('admin.accommodation.listing.bookings', $l) }}">{{ $l->name }}</option>@endforeach</select></x-admin.field>
    @endunless
    <x-admin.field label="Search" for="f-q"><input id="f-q" name="q" class="form-control" value="{{ request('q') }}" placeholder="Reference, order, name, phone, unit"></x-admin.field>
    @if($event)
        <x-admin.field label="Period" for="f-period"><select id="f-period" name="period" class="form-select"><option value="">All</option>@foreach($periods as $p)<option value="{{ $p->id }}" @selected((int) request('period') === $p->id)>{{ $p->name }}</option>@endforeach</select></x-admin.field>
        <x-admin.field label="Unit type" for="f-type"><select id="f-type" name="type" class="form-select"><option value="">All</option>@foreach($types as $t)<option value="{{ $t->id }}" @selected((int) request('type') === $t->id)>{{ $t->name }}</option>@endforeach</select></x-admin.field>
    @endif
    <x-admin.field label="On site on" for="f-date"><input type="date" id="f-date" name="date" class="form-control" value="{{ request('date') }}"></x-admin.field>
    <x-admin.field label="Stay status" for="f-status"><select id="f-status" name="status" class="form-select"><option value="">All</option>@foreach(['held' => 'Held', 'confirmed' => 'Confirmed', 'checked_in' => 'Checked in', 'checked_out' => 'Checked out', 'conflict' => 'Needs review', 'cancelled' => 'Cancelled', 'no_show' => 'No-show', 'expired' => 'Hold expired', 'released' => 'Released'] as $v => $l)<option value="{{ $v }}" @selected(request('status') === $v)>{{ $l }}</option>@endforeach</select></x-admin.field>
    <x-admin.field label="Payment" for="f-pay"><select id="f-pay" name="payment" class="form-select"><option value="">All</option>@foreach(['paid' => 'Paid', 'pending_payment' => 'Awaiting payment', 'pending_approval' => 'Awaiting approval', 'partially_refunded' => 'Partially refunded', 'refunded' => 'Refunded', 'canceled' => 'Canceled'] as $v => $l)<option value="{{ $v }}" @selected(request('payment') === $v)>{{ $l }}</option>@endforeach</select></x-admin.field>
    <x-admin.field label="Source" for="f-src"><select id="f-src" name="source" class="form-select"><option value="">All</option><option value="checkout" @selected(request('source') === 'checkout')>New checkout</option><option value="legacy_import" @selected(request('source') === 'legacy_import')>Earlier sale (imported)</option></select></x-admin.field>
</x-admin.filters>

<x-admin.card :flush="true">
    @if($reservations->isEmpty())
        <x-admin.empty title="No bookings match" icon="fa-campground" />
    @else
    <x-admin.table :stack="true" caption="Stay bookings">
        <thead><tr><th>Reference</th><th>Booking contact</th><th>Stay &amp; unit</th><th>Price</th><th>Status</th><th></th></tr></thead>
        <tbody>
        @foreach($reservations as $r)
            <tr>
                <td data-label="Reference"><b>{{ $r->booking_reference }}</b>@if($r->source === 'legacy_import')<div><x-admin.badge>Earlier sale</x-admin.badge></div>@endif</td>
                <td data-label="Contact">@if($r->order){{ trim(($r->order->customer?->first_name ?? '').' '.($r->order->customer?->last_name ?? '')) ?: '—' }}<div class="a-muted" style="font-size:13px">{{ $r->order->customer?->phone }} · #{{ $r->order->order_number }}</div>@else<span class="a-muted">Staff block (no order)</span>@endif</td>
                <td data-label="Stay"><b>{{ $r->snap('unit_type_name', $r->unitType?->name) }}</b> · {{ $r->snap('period_name', $r->period?->name) }}<div class="a-muted" style="font-size:13px">{{ \App\Support\StayFormat::local($r->snap('local_check_in'), 'j M Y, g:i A') }} → {{ \App\Support\StayFormat::local($r->snap('local_check_out'), 'j M Y, g:i A') }}</div><div style="font-size:13px">Unit <b>{{ $r->unit?->code ?? 'not assigned' }}</b></div></td>
                <td data-label="Price">{{ number_format((float) $r->price, 0) }} {{ $r->currency }}</td>
                <td data-label="Status">@include('admin.accommodation._status', ['status' => $r->status, 'label' => $r->statusLabel()])@if($r->order)<div style="margin-top:4px"><x-admin.status :status="$r->order->status" /></div>@endif</td>
                <td><a class="a-btn a-btn--outline a-btn--sm" href="{{ route('admin.accommodation.reservations.show', $r) }}">Open</a></td>
            </tr>
        @endforeach
        </tbody>
    </x-admin.table>
    @endif
</x-admin.card>
<x-admin.pager :paginator="$reservations" />
@endsection
