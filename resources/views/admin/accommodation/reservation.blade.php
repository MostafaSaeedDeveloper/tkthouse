@extends('admin.master')
@section('title', 'Stay '.$reservation->booking_reference)
@include('admin.accommodation._styles')

@section('content')
@php
    $r = $reservation;
    $o = $r->order;
    $labels = ['check_in' => ['Record handover (arrival)', 'a-btn--primary', 'Hand over unit '.($r->unit?->code ?? '').' to the guest now?'],
               'check_out' => ['Record return (departure)', 'a-btn--primary', 'Record that unit '.($r->unit?->code ?? '').' was returned?'],
               'no_show' => ['Mark no-show', 'a-btn--outline', 'Mark this booking as a no-show? The unit is not freed automatically for re-sale of this period.'],
               'cancel' => ['Cancel booking', 'a-btn--danger', 'Cancel this stay? The unit becomes free for this period. Payments and refunds are NOT changed here.']];
@endphp
<x-admin.page-header :title="'Stay '.$r->booking_reference" :subtitle="$r->event?->name" :crumbs="['Dashboard' => route('admin.dashboard'), 'Accommodation' => route('admin.accommodation.index'), 'Bookings' => route('admin.accommodation.listing.bookings', $r->event), $r->booking_reference]">
    @if($o && auth()->user()->can('orders.view'))<a href="{{ route('admin.orders.show', $o) }}" class="a-btn a-btn--outline"><i class="fa fa-receipt"></i> Order #{{ $o->order_number }}</a>@endif
</x-admin.page-header>
<x-admin.flash />
@if($errors->any())<x-admin.alert type="danger">@foreach($errors->all() as $e)<div>{{ $e }}</div>@endforeach</x-admin.alert>@endif
@if($r->status === 'conflict')
    <x-admin.alert type="danger"><b>Paid, but no unit could be assigned</b> (the stock was taken while the payment was pending). Assign a free unit below, or cancel and refund through the normal refund process. No voucher was sent.</x-admin.alert>
@endif

<div class="a-stay-grid a-stay-grid--2">
    <div class="a-stay-grid">
        <x-admin.card title="Stay">
            <dl class="a-stay-dl">
                <dt>Status</dt><dd>@include('admin.accommodation._status', ['status' => $r->status, 'label' => $r->statusLabel()])</dd>
                <dt>Unit type</dt><dd>{{ $r->snap('unit_type_name', $r->unitType?->name) }} @if($r->snap('capacity'))<span class="a-muted">· {{ $r->snap('capacity') }}</span>@endif</dd>
                <dt>Unit</dt><dd><b>{{ $r->unit?->code ?? 'Not assigned' }}</b></dd>
                <dt>Period</dt><dd>{{ $r->snap('period_name', $r->period?->name) }}</dd>
                <dt>Arrival</dt><dd>{{ \App\Support\StayFormat::local($r->snap('local_check_in')) }} <span class="a-muted">({{ $r->snap('timezone') }})</span></dd>
                <dt>Departure</dt><dd>{{ \App\Support\StayFormat::local($r->snap('local_check_out')) }}</dd>
                <dt>Price</dt><dd>{{ \App\Support\StayFormat::money($r->price, $r->currency) }} <span class="a-muted">per unit, whole stay</span></dd>
                @if($r->checked_in_at)<dt>Handed over</dt><dd>{{ $r->checked_in_at->format('D j M Y, g:i A') }}</dd>@endif
                @if($r->checked_out_at)<dt>Returned</dt><dd>{{ $r->checked_out_at->format('D j M Y, g:i A') }}</dd>@endif
                @if($r->hold_expires_at && $r->status === 'held')<dt>Hold until</dt><dd>{{ $r->hold_expires_at->format('D j M Y, g:i A') }}</dd>@endif
                <dt>Source</dt><dd>{{ $r->source === 'legacy_import' ? 'Earlier After Hours sale (imported)' : ($r->source === 'checkout' ? 'Accommodation checkout' : ucfirst($r->source)) }}@if($r->legacy_reference)<div class="a-muted" style="font-size:13px">Original tickets: {{ $r->legacy_reference }} (unchanged)</div>@endif</dd>
                @if($r->snap('booking_terms'))<dt>Terms (as booked)</dt><dd style="white-space:pre-line">{{ $r->snap('booking_terms') }}</dd>@endif
            </dl>
        </x-admin.card>

        @if($actions->isNotEmpty() && (auth()->user()->can('accommodation.operate') || auth()->user()->can('accommodation.manage')))
        <x-admin.card title="Front desk" subtitle="Arrival and departure are recorded here only. Admission tickets, QR codes and the scanner are not affected.">
            <div class="a-stay-actions">
                @foreach($actions as $action)
                    @continue(! auth()->user()->can($action === 'cancel' ? 'accommodation.manage' : 'accommodation.operate'))
                    <form method="POST" action="{{ route('admin.accommodation.reservations.transition', $r) }}" data-a-confirm="{{ $labels[$action][2] }}" data-a-confirm-title="{{ $labels[$action][0] }}" data-a-confirm-ok="Confirm">
                        @csrf
                        <input type="hidden" name="action" value="{{ $action }}">
                        <button class="a-btn {{ $labels[$action][1] }}" @disabled($action === 'check_in' && ! $r->stay_unit_id)>{{ $labels[$action][0] }}</button>
                    </form>
                @endforeach
            </div>
        </x-admin.card>
        @endif

        @if($freeUnits->isNotEmpty() && auth()->user()->can('accommodation.manage'))
        <x-admin.card title="{{ $r->stay_unit_id ? 'Move to another unit' : 'Assign a unit' }}" subtitle="Only units of the same type that are free for this whole stay are listed.">
            <form method="POST" action="{{ route('admin.accommodation.reservations.assign', $r) }}" class="a-stay-inline">
                @csrf
                <x-admin.field label="Unit" for="unit"><select id="unit" name="stay_unit_id" class="form-select">@foreach($freeUnits as $u)<option value="{{ $u->id }}">{{ $u->code }}</option>@endforeach</select></x-admin.field>
                <button class="a-btn a-btn--outline" type="submit">Save unit</button>
            </form>
        </x-admin.card>
        @endif
    </div>

    <div class="a-stay-grid">
        <x-admin.card title="Booking contact" subtitle="One contact per order; no per-guest names are collected.">
            <dl class="a-stay-dl">
                <dt>Name</dt><dd>{{ trim(($o?->customer?->first_name ?? '').' '.($o?->customer?->last_name ?? '')) ?: '—' }}</dd>
                <dt>Phone</dt><dd>{{ $o?->customer?->phone ?? '—' }}</dd>
                <dt>Email</dt><dd>{{ $o?->customer?->email ?? '—' }}</dd>
                <dt>Order</dt><dd>#{{ $o?->order_number }} @if($o)<x-admin.status :status="$o->status" />@endif</dd>
            </dl>
        </x-admin.card>
        <x-admin.card title="History">
            <ul class="a-stay-timeline">
                <li><b>Created</b><small>{{ $r->created_at?->format('j M Y, g:i A') }}</small></li>
                @foreach($r->activity as $a)
                    <li><b>{{ ucfirst(str_replace('_', ' ', $a->action)) }}</b>@if($a->from_status) <span class="a-muted">{{ $a->from_status }} → {{ $a->to_status }}</span>@endif
                        <small>{{ $a->created_at?->format('j M Y, g:i A') }} · {{ $a->actor?->name ?? 'system' }}@if(data_get($a->properties, 'note')) · “{{ data_get($a->properties, 'note') }}”@endif</small></li>
                @endforeach
            </ul>
        </x-admin.card>
    </div>
</div>
@endsection
