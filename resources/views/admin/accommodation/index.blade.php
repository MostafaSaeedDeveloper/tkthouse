@extends('admin.master')
@section('title', 'Accommodation')
@include('admin.accommodation._styles')

@section('content')
<x-admin.page-header title="Accommodation" subtitle="Stay listings: fixed periods, physical units and a rate per unit per period." :crumbs="['Dashboard' => route('admin.dashboard'), 'Accommodation']">
    <a href="{{ route('admin.accommodation.bookings') }}" class="a-btn a-btn--outline"><i class="fa fa-list"></i> All bookings</a>
    @can('events.create')<a href="{{ route('admin.events.create', ['type' => 'accommodation']) }}" class="a-btn a-btn--primary"><i class="fa fa-plus"></i> New accommodation listing</a>@endcan
</x-admin.page-header>
<x-admin.flash />

<x-admin.card :flush="true">
    @if($listings->isEmpty())
        <x-admin.empty title="No accommodation listings yet" text="Create an event and choose the Accommodation type, or prepare After Hours with php artisan accommodation:after-hours --dry-run." icon="fa-campground" />
    @else
        <x-admin.table :stack="true" caption="Accommodation listings">
            <thead><tr><th>Listing</th><th>Linked event</th><th>Status</th><th>Units</th><th>Booked</th><th>Held</th><th>Needs review</th><th></th></tr></thead>
            <tbody>
            @foreach($listings as $l)
                @php $s = $stats->get($l->id, collect()); $n = fn (...$st) => (int) $s->whereIn('status', $st)->sum('n'); @endphp
                <tr>
                    <td data-label="Listing"><b>{{ $l->name }}</b><div class="a-muted" style="font-size:13px">{{ $l->location }}</div></td>
                    <td data-label="Linked event">{{ $l->sourceEvent?->name ?? '—' }}</td>
                    <td data-label="Status">
                        <x-admin.status :status="$l->status" kind="event" />
                        @if($l->stay_sales_paused_at)<x-admin.badge variant="warning">Sales paused</x-admin.badge>@endif
                    </td>
                    <td data-label="Units">{{ (int) ($units[$l->id] ?? 0) }}</td>
                    <td data-label="Booked">{{ $n('confirmed', 'checked_in', 'checked_out') }}</td>
                    <td data-label="Held">{{ $n('held') }}</td>
                    <td data-label="Needs review">@if($c = $n('conflict'))<x-admin.badge variant="danger">{{ $c }}</x-admin.badge>@else 0 @endif</td>
                    <td class="a-stay-actions">
                        <a class="a-btn a-btn--outline a-btn--sm" href="{{ route('admin.accommodation.setup', $l) }}">Setup</a>
                        <a class="a-btn a-btn--outline a-btn--sm" href="{{ route('admin.accommodation.listing.bookings', $l) }}">Bookings</a>
                        @if($l->setup_key)@can('accommodation.manage')<a class="a-btn a-btn--primary a-btn--sm" href="{{ route('admin.accommodation.review', $l) }}">Review &amp; cutover</a>@endcan @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </x-admin.table>
    @endif
</x-admin.card>
@endsection
