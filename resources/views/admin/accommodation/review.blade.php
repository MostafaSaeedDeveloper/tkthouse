@extends('admin.master')
@section('title', 'Review & cutover · '.$event->name)
@include('admin.accommodation._styles')

@section('content')
@php
    $source = $event->sourceEvent;
    $canCut = auth()->user()->can('accommodation.cutover');
    $live = $event->status === 'active' && ! $event->stay_sales_paused_at;
    $catLabel = ['paid' => 'Paid', 'pending' => 'Pending', 'partial_refund' => 'Partially refunded', 'closed' => 'Closed / refunded / cancelled'];
@endphp
<x-admin.page-header title="Review & cutover" :subtitle="$event->name.' ← '.($source?->name ?? 'missing source')" :crumbs="['Dashboard' => route('admin.dashboard'), 'Accommodation' => route('admin.accommodation.index'), $event->name => route('admin.accommodation.setup', $event), 'Review']">
    <a href="{{ route('admin.accommodation.setup', $event) }}" class="a-btn a-btn--outline">Setup</a>
    <form method="POST" action="{{ route('admin.accommodation.review.action', $event) }}">@csrf<input type="hidden" name="action" value="refresh"><button class="a-btn a-btn--outline" title="Re-reads the source event; never overwrites your edits"><i class="fa fa-rotate"></i> Re-check source</button></form>
</x-admin.page-header>
<x-admin.flash />
@if($errors->any())<x-admin.alert type="danger"><b>Not done.</b> @foreach($errors->all() as $e)<div>{{ $e }}</div>@endforeach</x-admin.alert>@endif

<x-admin.alert type="info">
    This screen prepares <b>{{ $event->name }}</b> from the existing <b>{{ $source?->name }}</b> accommodation products. Nothing here changes {{ $source?->name }}'s
    tickets, QR codes, scanner, orders, payments or messages. Earlier buyers keep what they have; reviewed bookings are only <em>attached</em> to stay inventory.
</x-admin.alert>

<div class="a-stay-grid">
<div class="a-stay-grid">
    <x-admin.card title="1. Source event" subtitle="Read from the database (authoritative).">
        @if($source)
            <dl class="a-stay-dl">
                <dt>Event</dt><dd>#{{ $source->id }} {{ $source->name }} · /events/{{ $source->slug }}</dd>
                <dt>Dates</dt><dd>{{ $source->formatted_date_range }}</dd>
                <dt>Venue</dt><dd>{{ $source->location }}</dd>
                <dt>Status</dt><dd><x-admin.status :status="$source->status" kind="event" /></dd>
            </dl>
            @if($preview)
                @foreach(array_merge($preview['warnings'] ?? [], $preview['ambiguous'] ?? [], $preview['blocked'] ?? []) as $w)<x-admin.alert type="warning" style="margin-top:10px">{{ $w }}</x-admin.alert>@endforeach
            @endif
        @else
            <x-admin.alert type="danger">The source event is missing.</x-admin.alert>
        @endif
        @foreach($drift as $d)<x-admin.alert type="warning" style="margin-top:10px">Changed since review: {{ $d }}</x-admin.alert>@endforeach
    </x-admin.card>

    <x-admin.card id="mappings" title="2. Product mapping" subtitle="Which old After Hours product becomes which unit type, and which stay it granted. Only confirmed mappings are retired at cutover; unrelated products are never touched.">
        @if($mappings->isEmpty())
            <x-admin.empty title="No candidate products" icon="fa-link" />
        @else
        <form method="POST" action="{{ route('admin.accommodation.review.action', $event) }}">
            @csrf <input type="hidden" name="action" value="mappings">
            <x-admin.table :compact="true" :stack="true" class="a-stay-table" caption="Product mapping">
                <thead><tr><th>Old product &amp; sales</th><th>Unit type</th><th>Stay it granted</th><th>Decision</th></tr></thead>
                <tbody>
                @foreach($mappings as $m)
                    @php $ev = collect($preview['candidates'] ?? [])->firstWhere('ticket_id', $m->source_event_ticket_id)['evidence'] ?? null; @endphp
                    <tr>
                        <td data-label="Old product"><b>#{{ $m->source_event_ticket_id }} {{ $m->sourceTicket?->name ?? '(deleted)' }}</b>
                            <div class="a-muted" style="font-size:13px">{{ number_format((float) ($m->sourceTicket?->price ?? 0), 0) }} EGP · {{ $m->sourceTicket?->status }} · max {{ $m->sourceTicket?->max_per_order ?? '—' }}/order @if($m->retired_at)· <b>retired {{ $m->retired_at->format('j M') }}</b>@endif</div>
                            <div class="a-muted" style="font-size:13px">@if($ev){{ collect($ev['quantity_by_status'] ?? [])->map(fn ($q, $s) => "$s: $q")->implode(', ') ?: 'no sales' }}@if(!empty($ev['issued_tickets'])) · {{ $ev['issued_tickets'] }} issued ticket(s)@endif @else — @endif</div></td>
                        <td data-label="Unit type"><select class="form-select" name="mappings[{{ $m->id }}][stay_unit_type_id]" @disabled($m->retired_at)><option value="">—</option>@foreach($types as $t)<option value="{{ $t->id }}" @selected($m->stay_unit_type_id === $t->id)>{{ $t->name }}</option>@endforeach</select></td>
                        <td data-label="Stay granted"><select class="form-select" name="mappings[{{ $m->id }}][stay_period_id]" @disabled($m->retired_at)><option value="">Unknown — decide per order</option>@foreach($periods as $p)<option value="{{ $p->id }}" @selected($m->stay_period_id === $p->id)>{{ $p->name }} ({{ $p->shortRangeLabel() }})</option>@endforeach</select></td>
                        <td data-label="Decision"><select class="form-select" name="mappings[{{ $m->id }}][status]" @disabled($m->retired_at)>@foreach(['proposed' => 'Proposed (not reviewed)', 'confirmed' => 'Confirmed', 'rejected' => 'Not accommodation — leave alone'] as $v => $l)<option value="{{ $v }}" @selected($m->status === $v)>{{ $l }}</option>@endforeach</select></td>
                    </tr>
                @endforeach
                </tbody>
            </x-admin.table>
            <div class="a-stay-actions" style="margin-top:10px"><button class="a-btn a-btn--primary">Save mapping</button></div>
        </form>
        <form method="POST" action="{{ route('admin.accommodation.review.action', $event) }}" style="margin-top:8px">@csrf<input type="hidden" name="action" value="confirm_proposed"><button class="a-btn a-btn--outline a-btn--sm">Confirm all proposed mappings as shown</button></form>
        @endif
    </x-admin.card>

    <x-admin.card id="legacy" title="3. Earlier sales" subtitle="Order lines of the mapped products. Decide which ones receive a stay. Closed orders are never imported. Lines matched by name only (no product link) always need a manual decision.">
        @if($items->isEmpty())
            <x-admin.empty title="No earlier sales of the mapped products" icon="fa-receipt" />
        @else
        <form method="POST" action="{{ route('admin.accommodation.review.action', $event) }}">
            @csrf <input type="hidden" name="action" value="decisions">
            <x-admin.table :compact="true" :stack="true" class="a-stay-table" caption="Earlier sales">
                <thead><tr><th>Order line</th><th>Units</th><th>Proposed</th><th>Decision</th><th>Stay</th><th>Applied</th></tr></thead>
                <tbody>
                @foreach($items as $row)
                    @php $it = $row['item']; $d = $row['decision']; $locked = $row['applied'] > 0; @endphp
                    <tr>
                        <td data-label="Order line">#{{ $row['order']?->order_number ?? '?' }} · item {{ $it->id }}<div class="a-muted" style="font-size:13px">{{ $it->ticket_name }}@unless($row['linked']) · <b>name match only</b>@endunless @if($row['tickets']) · tickets {{ implode(', ', $row['tickets']) }}@endif</div>
                            <div style="font-size:13px"><b>{{ $catLabel[$row['category']] ?? $row['category'] }}</b></div></td>
                        <td data-label="Units">{{ $row['quantity'] }}</td>
                        <td data-label="Proposed"><x-admin.badge :variant="$row['proposed'] === 'import' ? 'success' : ($row['proposed'] === 'skip' ? 'default' : 'warning')">{{ ucfirst($row['proposed']) }}</x-admin.badge></td>
                        <td data-label="Decision"><select class="form-select" name="decisions[{{ $it->id }}][decision]" @disabled($locked)>@foreach(['pending' => 'Not decided', 'import' => 'Give a stay', 'skip' => 'No stay'] as $v => $l)<option value="{{ $v }}" @selected(($d?->decision ?? 'pending') === $v)>{{ $l }}</option>@endforeach</select></td>
                        <td data-label="Stay"><select class="form-select" name="decisions[{{ $it->id }}][stay_period_id]" @disabled($locked)><option value="">—</option>@foreach($periods as $p)<option value="{{ $p->id }}" @selected((int) $row['period_id'] === $p->id)>{{ $p->name }}</option>@endforeach</select></td>
                        <td data-label="Applied">{{ $row['applied'] }}/{{ $row['quantity'] }}</td>
                    </tr>
                @endforeach
                </tbody>
            </x-admin.table>
            <div class="a-stay-actions" style="margin-top:10px"><button class="a-btn a-btn--primary">Save decisions</button></div>
        </form>
        <div class="a-stay-actions" style="margin-top:8px">
            <form method="POST" action="{{ route('admin.accommodation.review.action', $event) }}">@csrf<input type="hidden" name="action" value="accept_proposals"><button class="a-btn a-btn--outline a-btn--sm">Accept the proposed import/skip for undecided lines</button></form>
            <form method="POST" action="{{ route('admin.accommodation.review.action', $event) }}" data-a-confirm="Attach units to every line decided as “Give a stay”? Orders, payments, tickets and QR codes are not changed and nobody is messaged." data-a-confirm-title="Apply reviewed bookings" data-a-confirm-ok="Apply">@csrf<input type="hidden" name="action" value="apply"><button class="a-btn a-btn--outline a-btn--sm">Apply reviewed bookings to inventory</button></form>
        </div>
        @endif
    </x-admin.card>
</div>

<div class="a-stay-grid">
    <x-admin.card title="4. Cutover" :subtitle="$live ? 'Live: new stays sell through the accommodation page.' : 'Not live.'">
        <ul class="a-stay-check">
            @forelse($readiness['blocking'] as $b)<li><i class="fa fa-circle-xmark" aria-hidden="true"></i><span>{{ $b }}</span></li>@empty<li><i class="fa fa-circle-check" aria-hidden="true"></i><span>All checks pass.</span></li>@endforelse
            @foreach($readiness['warnings'] as $w)<li><i class="fa fa-triangle-exclamation" aria-hidden="true"></i><span>{{ $w }}</span></li>@endforeach
        </ul>
        @if($canCut)
            @unless($live)
                <form method="POST" action="{{ route('admin.accommodation.review.action', $event) }}" style="margin-top:14px" data-a-confirm="Activate now? The confirmed old products stop selling and the accommodation page opens. Earlier tickets keep working unchanged." data-a-confirm-title="Activate accommodation" data-a-confirm-ok="Activate">
                    @csrf <input type="hidden" name="action" value="activate">
                    <label class="form-check"><input class="form-check-input" type="checkbox" name="confirm" value="1"> I reviewed the mapping, earlier sales, periods, stock and rates.</label>
                    <button class="a-btn a-btn--primary" style="margin-top:8px" @disabled($readiness['blocking'] !== [])>Activate accommodation</button>
                </form>
            @endunless
            @if($event->status === 'active')
                <form method="POST" action="{{ route('admin.accommodation.review.action', $event) }}" style="margin-top:14px" data-a-confirm="Pause new stay sales? Nothing is deleted. With the box ticked the retired old products are reopened (only when no new checkout still holds units)." data-a-confirm-title="Pause / roll back" data-a-confirm-ok="Pause">
                    @csrf <input type="hidden" name="action" value="rollback">
                    <label class="form-check"><input class="form-check-input" type="checkbox" name="reopen_legacy" value="1"> Also reopen the old After Hours products</label>
                    <button class="a-btn a-btn--outline" style="margin-top:8px">Pause / roll back</button>
                </form>
            @endif
        @else
            <p class="a-hint" style="margin-top:10px">Activation needs the “accommodation.cutover” permission.</p>
        @endif
    </x-admin.card>
</div>
</div>
@endsection
