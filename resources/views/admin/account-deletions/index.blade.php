@extends('admin.master')
@section('title', 'Account deletion requests')

@section('content')
@php
    $sortLink = function (string $col, string $label) use ($sort, $dir) {
        $next = $sort === $col && $dir === 'desc' ? 'asc' : 'desc';
        $arrow = $sort === $col ? ($dir === 'desc' ? ' ↓' : ' ↑') : '';
        $aria = $sort === $col ? ($dir === 'desc' ? 'descending' : 'ascending') : 'none';
        return '<a href="'.e(request()->fullUrlWithQuery(['sort' => $col, 'dir' => $next, 'page' => null])).'" aria-sort="'.$aria.'">'.e($label).$arrow.'</a>';
    };
    $open = (int) ($counts['pending'] ?? 0) + (int) ($counts['in_review'] ?? 0);
@endphp
<x-admin.page-header title="Account deletion requests" subtitle="Customers who asked for their TKT House account to be deleted, from the website or the app. Each request must be reviewed and completed, or closed for a documented reason." :crumbs="['Dashboard' => route('admin.dashboard'), 'Customers', 'Account deletion requests']" />

<x-admin.flash />

@if($overdue > 0)
    <x-admin.alert type="warning"><strong>{{ $overdue }} {{ $overdue === 1 ? 'request has' : 'requests have' }} been open for more than {{ $days }} days.</strong>
        <a href="{{ route('admin.account-deletions.index', ['overdue' => 1]) }}">Show overdue requests</a></x-admin.alert>
@endif

<div class="a-grid a-grid--4">
    <x-admin.kpi label="Open" :value="$open" icon="fa-inbox" hint="Pending + in review" :href="route('admin.account-deletions.index', ['status' => 'open'])" />
    <x-admin.kpi label="Pending" :value="(int) ($counts['pending'] ?? 0)" icon="fa-hourglass-start" hint="Not yet picked up" :href="route('admin.account-deletions.index', ['status' => 'pending'])" />
    <x-admin.kpi label="Completed" :value="(int) ($counts['completed'] ?? 0)" icon="fa-circle-check" :href="route('admin.account-deletions.index', ['status' => 'completed'])" />
    <x-admin.kpi label="Rejected" :value="(int) ($counts['rejected'] ?? 0)" icon="fa-ban" :href="route('admin.account-deletions.index', ['status' => 'rejected'])" />
</div>

<x-admin.filters :action="route('admin.account-deletions.index')" :reset="route('admin.account-deletions.index')">
    <div class="a-field"><label class="form-label" for="dSearch">Search</label>
        <input type="search" id="dSearch" name="search" value="{{ request('search') }}" class="form-control" placeholder="DEL-000123, name or email" maxlength="120"></div>
    <div class="a-field"><label class="form-label" for="dStatus">Status</label>
        <select name="status" id="dStatus" class="form-select">
            <option value="">All statuses</option>
            <option value="open" @selected(request('status') === 'open')>Open (pending + in review)</option>
            @foreach(\App\Enums\AccountDeletionStatus::cases() as $case)
                <option value="{{ $case->value }}" @selected(request('status') === $case->value)>{{ $case->label() }}</option>
            @endforeach
        </select></div>
    <div class="a-field"><label class="form-label" for="dSource">Source</label>
        <select name="source" id="dSource" class="form-select">
            <option value="">All sources</option>
            @foreach(['web' => 'Website', 'android' => 'Android app', 'ios' => 'iOS app', 'app' => 'App (platform unknown)'] as $value => $label)
                <option value="{{ $value }}" @selected(request('source') === $value)>{{ $label }}</option>
            @endforeach
        </select></div>
    <div class="a-field"><label class="form-label" for="dOverdue">Handling time</label>
        <select name="overdue" id="dOverdue" class="form-select">
            <option value="">Any</option>
            <option value="1" @selected(request('overdue') === '1')>Overdue (open &gt; {{ $days }} days)</option>
        </select></div>
</x-admin.filters>

<x-admin.card flush title="Requests" :subtitle="$requests->total().' total'">
    @if($requests->isEmpty())
        <x-admin.empty icon="fa-user-xmark" title="No deletion requests" text="Requests from /account/delete and the app appear here." />
    @else
    <x-admin.table stack caption="Account deletion requests">
        <thead><tr>
            <th scope="col">{!! $sortLink('id', 'Request') !!}</th>
            <th scope="col">Customer</th>
            <th scope="col">Source</th>
            <th scope="col">{!! $sortLink('created_at', 'Requested') !!}</th>
            <th scope="col">{!! $sortLink('status', 'Status') !!}</th>
            <th scope="col">Reviewer</th>
            <th scope="col">{!! $sortLink('processed_at', 'Closed') !!}</th>
            <th scope="col" class="a-num">Actions</th>
        </tr></thead>
        <tbody>
        @foreach($requests as $r)
            <tr>
                <td data-label="Request"><a class="a-table__main" href="{{ route('admin.account-deletions.show', $r) }}">{{ $r->reference() }}</a></td>
                <td data-label="Customer" class="a-wrap">
                    @if($r->status === \App\Enums\AccountDeletionStatus::Completed)
                        <span class="a-muted">Deleted customer</span><div class="a-table__sub">{{ $r->email }}</div>
                    @else
                        {{ $r->user?->name ?? '—' }}<div class="a-table__sub">{{ $r->email }}</div>
                    @endif
                </td>
                <td data-label="Source">{{ $r->sourceLabel() }}</td>
                <td data-label="Requested">{{ $r->created_at?->format('d M Y, H:i') }}
                    @if($r->isOverdue())<div><x-admin.badge variant="danger">Overdue</x-admin.badge></div>@endif</td>
                <td data-label="Status"><x-admin.badge :variant="$r->status->badge()" dot>{{ $r->status->label() }}</x-admin.badge>
                    @if($r->isOnHold())<div class="a-table__sub">On hold</div>@endif</td>
                <td data-label="Reviewer">{{ $r->reviewer?->name ?? '—' }}</td>
                <td data-label="Closed">{{ $r->processed_at?->format('d M Y, H:i') ?? '—' }}</td>
                <td data-label="Actions"><div class="a-table__actions">
                    <a class="a-btn a-btn--outline a-btn--sm" href="{{ route('admin.account-deletions.show', $r) }}" aria-label="Open {{ $r->reference() }}"><i class="fa fa-eye" aria-hidden="true"></i></a>
                </div></td>
            </tr>
        @endforeach
        </tbody>
    </x-admin.table>
    <x-admin.pager :paginator="$requests" />
    @endif
</x-admin.card>
@endsection
