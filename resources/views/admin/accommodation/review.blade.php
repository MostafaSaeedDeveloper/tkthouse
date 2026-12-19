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

    @php
        $stateLabel = ['stay' => 'Accommodation product', 'unclassified' => 'Classify its product first', 'orphan' => 'No product link', 'mismatch' => 'Other event — check'];
        $classLabel = ['proposed' => 'To classify', 'confirmed' => 'Accommodation (stay)', 'rejected' => 'Admission — not a stay'];
        $foreignIds = $foreignMappings->pluck('id')->all();
        $admissionMaps = $mappings->where('status', 'rejected')->whereNotIn('id', $foreignIds);
        $otherMaps = $mappings->where('status', '!=', 'rejected')->whereNotIn('id', $foreignIds);
        $plainToClassify = $otherMaps->where('status', 'proposed')->filter(fn ($m) => ($m->snapshot['suggest'] ?? null) === 'admission' && ! ($products[$m->source_event_ticket_id]['deleted'] ?? false) && ! ($products[$m->source_event_ticket_id]['other_event'] ?? false))->count();
    @endphp
    <x-admin.card id="mappings" title="2. Products" subtitle="Every product of the source event, whatever its name, including deleted products that still have sales. Classify each one: accommodation (which unit type and stay it granted) or admission. Only confirmed accommodation products are retired at cutover; admission products and their sales are never touched.">
        @if($foreignMappings->isNotEmpty())
            <x-admin.alert type="danger" style="margin-bottom:12px">
                <b>{{ $foreignMappings->count() }} mapping(s) point at another event's product.</b> They are never an offer of {{ $source?->name }}, and every cutover step is blocked until they are released.
                <ul style="margin:6px 0">@foreach($foreignMappings as $fm)<li>#{{ $fm->source_event_ticket_id }} “{{ $fm->sourceTicket?->name }}” belongs to <b>{{ $fm->sourceTicket?->event?->name }}</b>@if($fm->retired_at) · retired by an earlier version (status before: {{ $fm->status_before_retire }})@endif</li>@endforeach</ul>
                @if($canCut)
                    <form method="POST" action="{{ route('admin.accommodation.review.action', $event) }}" data-a-confirm="Release these mappings? They are removed (audited). A product an earlier version switched off gets back the status it had before; nothing else changes." data-a-confirm-title="Release other-event mappings" data-a-confirm-ok="Release">@csrf<input type="hidden" name="action" value="release_foreign"><button class="a-btn a-btn--outline a-btn--sm">Release other-event mappings</button></form>
                @else
                    <span class="a-hint">Releasing needs the “accommodation.cutover” permission.</span>
                @endif
            </x-admin.alert>
        @endif
        @if($mappings->isEmpty())
            <x-admin.empty title="No products found yet: use “Re-check source”" icon="fa-link" />
        @else
        <form method="POST" action="{{ route('admin.accommodation.review.action', $event) }}">
            @csrf <input type="hidden" name="action" value="mappings">
            <x-admin.table :compact="true" :stack="true" class="a-stay-table" caption="Products">
                <thead><tr><th>Product &amp; sales</th><th>Unit type</th><th>Stay it granted</th><th>Classification</th></tr></thead>
                <tbody>
                @foreach($otherMaps as $m)
                    @php $p = $products[$m->source_event_ticket_id] ?? null; $ev = $m->snapshot['evidence'] ?? null; @endphp
                    <tr>
                        <td data-label="Product"><b>#{{ $m->source_event_ticket_id }} {{ $m->sourceTicket?->name ?? ($m->snapshot['name'] ?? '(deleted)') }}</b>
                            @if($p['deleted'] ?? ! $m->sourceTicket) <x-admin.badge variant="warning">Deleted product</x-admin.badge>@endif
                            @if(in_array($m->id, $driftedIds, true) && ! $m->retired_at)<x-admin.badge variant="warning">Changed since review</x-admin.badge>@endif
                            @if(($m->snapshot['suggest'] ?? null) === 'admission' && $m->status === 'proposed') <span class="a-muted" style="font-size:13px">· name looks like admission</span>@endif
                            <div class="a-muted" style="font-size:13px">@if($m->sourceTicket){{ number_format((float) $m->sourceTicket->price, 0) }} EGP · {{ $m->sourceTicket->status }} · max {{ $m->sourceTicket->max_per_order ?? '—' }}/order @endif @if($m->retired_at)· <b>retired {{ $m->retired_at->format('j M') }}</b>@endif</div>
                            <div class="a-muted" style="font-size:13px">@if($ev){{ collect($ev['quantity_by_status'] ?? [])->map(fn ($q, $s) => "$s: $q")->implode(', ') ?: 'no sales' }}@endif</div></td>
                        <td data-label="Unit type"><select class="form-select" name="mappings[{{ $m->id }}][stay_unit_type_id]" @disabled($m->retired_at)><option value="">—</option>@foreach($types as $t)<option value="{{ $t->id }}" @selected($m->stay_unit_type_id === $t->id)>{{ $t->name }}</option>@endforeach</select></td>
                        <td data-label="Stay granted"><select class="form-select" name="mappings[{{ $m->id }}][stay_period_id]" @disabled($m->retired_at)><option value="">Unknown — decide per order</option>@foreach($periods as $pe)<option value="{{ $pe->id }}" @selected($m->stay_period_id === $pe->id)>{{ $pe->name }} ({{ $pe->shortRangeLabel() }})</option>@endforeach</select></td>
                        <td data-label="Classification"><select class="form-select" name="mappings[{{ $m->id }}][status]" @disabled($m->retired_at)>@foreach($classLabel as $v => $l)<option value="{{ $v }}" @selected($m->status === $v)>{{ $l }}</option>@endforeach</select>
                            @if(in_array($m->id, $driftedIds, true) && ! $m->retired_at)
                                <label class="form-check" style="margin-top:6px;font-size:13px"><input class="form-check-input" type="checkbox" name="mappings[{{ $m->id }}][acknowledge]" value="1"> I reviewed the current product (name, price, status{{ $m->sourceTicket ? '' : ', deletion' }})</label>
                            @endif</td>
                    </tr>
                @endforeach
                </tbody>
            </x-admin.table>
            <div class="a-stay-actions" style="margin-top:10px;align-items:center;gap:8px;flex-wrap:wrap">
                <input class="form-control" name="mappings_reason" maxlength="500" placeholder="Reason for changing an earlier classification (required then)" style="max-width:420px">
                <button class="a-btn a-btn--primary">Save classification</button></div>
        </form>
        <div class="a-stay-actions" style="margin-top:8px">
            <form method="POST" action="{{ route('admin.accommodation.review.action', $event) }}">@csrf<input type="hidden" name="action" value="confirm_proposed"><button class="a-btn a-btn--outline a-btn--sm">Confirm the proposed accommodation products as shown</button></form>
            @if($plainToClassify)
                <form method="POST" action="{{ route('admin.accommodation.review.action', $event) }}" data-a-confirm="Classify the {{ $plainToClassify }} product(s) whose name does not look like accommodation as admission? Their sales stay exactly as they are." data-a-confirm-title="Classify as admission" data-a-confirm-ok="Classify">@csrf<input type="hidden" name="action" value="admission_rest"><button class="a-btn a-btn--outline a-btn--sm">Classify the {{ $plainToClassify }} plain-name product(s) as admission</button></form>
            @endif
        </div>
        @if($admissionMaps->isNotEmpty())
            <details style="margin-top:12px"><summary><b>{{ $admissionMaps->count() }} admission product(s)</b> · {{ $totals['admission']['lines'] ?? 0 }} line(s), {{ $totals['admission']['units'] ?? 0 }} unit(s) excluded from stays</summary>
                <h4 style="font-size:14px;margin:10px 0 4px">Correct a classification</h4>
                <p class="a-hint">If a product was wrongly classified as admission, change it here with the reason. It is audited; its order lines then come back into “Earlier sales” for a decision.</p>
                <form method="POST" action="{{ route('admin.accommodation.review.action', $event) }}">
                    @csrf <input type="hidden" name="action" value="mappings">
                    <x-admin.table :compact="true" :stack="true" class="a-stay-table" caption="Admission products">
                        <thead><tr><th>Product</th><th>Classification</th><th>Unit type</th><th>Stay it granted</th><th>Reason</th></tr></thead>
                        <tbody>
                        @foreach($admissionMaps as $m)
                            <tr>
                                <td data-label="Product">#{{ $m->source_event_ticket_id }} {{ $m->sourceTicket?->name ?? ($m->snapshot['name'] ?? '(deleted)') }}</td>
                                <td data-label="Classification"><select class="form-select" name="mappings[{{ $m->id }}][status]">@foreach($classLabel as $v => $l)<option value="{{ $v }}" @selected($m->status === $v)>{{ $l }}</option>@endforeach</select></td>
                                <td data-label="Unit type"><select class="form-select" name="mappings[{{ $m->id }}][stay_unit_type_id]"><option value="">—</option>@foreach($types as $t)<option value="{{ $t->id }}">{{ $t->name }}</option>@endforeach</select></td>
                                <td data-label="Stay granted"><select class="form-select" name="mappings[{{ $m->id }}][stay_period_id]"><option value="">Unknown — decide per order</option>@foreach($periods as $pe)<option value="{{ $pe->id }}">{{ $pe->name }}</option>@endforeach</select></td>
                                <td data-label="Reason"><input class="form-control" name="mappings[{{ $m->id }}][reason]" maxlength="500" placeholder="Why it is not admission"></td>
                            </tr>
                        @endforeach
                        </tbody>
                    </x-admin.table>
                    <div class="a-stay-actions" style="margin-top:8px"><button class="a-btn a-btn--outline a-btn--sm">Save corrections</button></div>
                </form>
            </details>
        @endif
        @endif
    </x-admin.card>

    <x-admin.card id="legacy" title="3. Earlier sales" subtitle="Every order line of the source except admission products, each line and quantity once. Only a reviewer's decision grants a stay. Lines without a product link, unproven refunds and declined paid lines need a reason.">
        @if($totals)
            <div class="a-stay-kpis" style="display:flex;flex-wrap:wrap;gap:14px;margin-bottom:12px;font-size:14px">
                <span><b>{{ $totals['lines'] }}</b> lines / <b>{{ $totals['units'] }}</b> units in total</span>
                <span><b>{{ $totals['admission']['units'] }}</b> admission units excluded</span>
                <span><b>{{ $totals['entitled_units'] }}</b> proven stay units</span>
                <span><b>{{ $totals['import_units'] }}</b> to import · <b>{{ $totals['applied_units'] }}</b> applied</span>
                @if($totals['unproven_lines'])<span class="text-danger"><b>{{ $totals['unproven_lines'] }}</b> unproven</span>@endif
                @if($totals['stale_lines'])<span class="text-danger"><b>{{ $totals['stale_lines'] }}</b> out of date</span>@endif
            </div>
        @endif
        @if($textGroups->isNotEmpty())
            <h4 style="font-size:15px;margin:6px 0">Undecided lines without a product link, by their text</h4>
            <p class="a-hint">A group decision applies only to the lines listed (already decided lines are never included). If a line is added or decided meanwhile, nothing is saved and you are asked to reload.</p>
            @foreach($textGroups as $text => $group)
                <form method="POST" action="{{ route('admin.accommodation.review.action', $event) }}" class="a-stay-actions" style="align-items:flex-end;flex-wrap:wrap;gap:8px;margin-bottom:8px">
                    @csrf <input type="hidden" name="action" value="text_group"><input type="hidden" name="text" value="{{ $text }}">
                    @foreach($group as $g)<input type="hidden" name="items[]" value="{{ $g['item']->id }}">@endforeach
                    <div style="min-width:220px"><b>“{{ $text }}”</b><div class="a-muted" style="font-size:13px">{{ $group->count() }} line(s), {{ $group->sum('quantity') }} unit(s): items {{ $group->map(fn ($g) => '#'.$g['item']->id)->implode(', ') }}</div></div>
                    <select class="form-select" name="decision" style="max-width:150px"><option value="skip">No stay (admission)</option><option value="import">Give a stay</option></select>
                    <select class="form-select" name="stay_unit_type_id" style="max-width:140px"><option value="">Unit type</option>@foreach($types as $t)<option value="{{ $t->id }}">{{ $t->name }}</option>@endforeach</select>
                    <select class="form-select" name="stay_period_id" style="max-width:140px"><option value="">Stay</option>@foreach($periods as $pe)<option value="{{ $pe->id }}">{{ $pe->name }}</option>@endforeach</select>
                    <input class="form-control" name="reason" required maxlength="500" placeholder="Reason / record checked" style="max-width:240px">
                    <button class="a-btn a-btn--outline a-btn--sm">Decide these lines</button>
                </form>
            @endforeach
        @endif
        @if($items->isEmpty())
            <x-admin.empty title="No open order lines to review" icon="fa-receipt" />
        @else
        <form method="POST" action="{{ route('admin.accommodation.review.action', $event) }}">
            @csrf <input type="hidden" name="action" value="decisions">
            <x-admin.table :compact="true" :stack="true" class="a-stay-table" caption="Earlier sales">
                <thead><tr><th>Order line</th><th>Units</th><th>Decision</th><th>Stay &amp; type</th><th>Quantity &amp; reason</th><th>Applied</th></tr></thead>
                <tbody>
                @foreach($items as $row)
                    @php $it = $row['item']; $d = $row['decision']; $holds = count($row['covered']); @endphp
                    <tr>
                        <td data-label="Order line">#{{ $row['order']?->order_number ?? '?' }} · item {{ $it->id }} <x-admin.badge :variant="$row['state'] === 'stay' ? 'default' : 'warning'">{{ $stateLabel[$row['state']] }}</x-admin.badge>
                            <div class="a-muted" style="font-size:13px">{{ $it->ticket_name }} @if($row['tickets']) · tickets {{ implode(', ', $row['tickets']) }}@endif</div>
                            <div style="font-size:13px"><b>{{ $catLabel[$row['category']] ?? $row['category'] }}</b> · {{ $row['basis_text'] }}</div>
                            @if($row['stale'])<div class="text-danger" style="font-size:13px"><b>Changed since it was decided: review again.</b></div>@endif
                            @if($row['excess'])<div class="text-danger" style="font-size:13px"><b>Holds unit(s) {{ implode(', ', $row['excess']) }} beyond the verified quantity: cancel them from the reservation page.</b></div>@endif
                            @if($row['wrong_terms'])<div class="text-danger" style="font-size:13px"><b>Unit(s) {{ implode(', ', $row['wrong_terms']) }} hold different terms than reviewed: cancel them from the reservation page, then apply again.</b></div>@endif
                            @if($holds)<div class="a-muted" style="font-size:12px">Holds {{ $holds }} stay(s): a change needs a reason; existing stays are never changed automatically.</div>@endif</td>
                        <td data-label="Units">{{ $row['quantity'] }}<div class="a-muted" style="font-size:13px">proven: {{ $row['entitled'] ?? '?' }}</div></td>
                        <td data-label="Decision"><select class="form-select" name="decisions[{{ $it->id }}][decision]">@foreach(['pending' => 'Not decided', 'import' => 'Give a stay', 'skip' => 'No stay'] as $v => $l)<option value="{{ $v }}" @selected(($d?->decision ?? 'pending') === $v)>{{ $l }}</option>@endforeach</select>
                            <div class="a-muted" style="font-size:12px">Proposed: {{ $row['proposed'] }}</div></td>
                        <td data-label="Stay & type"><select class="form-select" name="decisions[{{ $it->id }}][stay_period_id]"><option value="">Stay —</option>@foreach($periods as $pe)<option value="{{ $pe->id }}" @selected((int) $row['period_id'] === $pe->id)>{{ $pe->name }}</option>@endforeach</select>
                            @if($row['state'] !== 'stay')<select class="form-select" style="margin-top:4px" name="decisions[{{ $it->id }}][stay_unit_type_id]"><option value="">Unit type —</option>@foreach($types as $t)<option value="{{ $t->id }}" @selected((int) $row['unit_type_id'] === $t->id)>{{ $t->name }}</option>@endforeach</select>@endif</td>
                        <td data-label="Quantity & reason"><input class="form-control" type="number" min="0" max="{{ $row['quantity'] }}" name="decisions[{{ $it->id }}][quantity]" value="{{ $d?->quantity }}" placeholder="{{ $row['entitled'] ?? 'required' }}" style="max-width:110px">
                            <input class="form-control" style="margin-top:4px" name="decisions[{{ $it->id }}][reason]" value="{{ $d?->reason }}" maxlength="500" placeholder="Reason / record checked"></td>
                        <td data-label="Applied">{{ $row['applied'] }}/{{ $row['target'] }}</td>
                    </tr>
                @endforeach
                </tbody>
            </x-admin.table>
            <div class="a-stay-actions" style="margin-top:10px"><button class="a-btn a-btn--primary">Save decisions</button></div>
        </form>
        <div class="a-stay-actions" style="margin-top:8px">
            <form method="POST" action="{{ route('admin.accommodation.review.action', $event) }}">@csrf<input type="hidden" name="action" value="accept_proposals"><button class="a-btn a-btn--outline a-btn--sm">Accept the proposed import/skip for undecided lines</button></form>
            <form method="POST" action="{{ route('admin.accommodation.review.action', $event) }}" data-a-confirm="Attach units to every line decided as “Give a stay”? Each line is re-checked first. Orders, payments, tickets and QR codes are not changed and nobody is messaged." data-a-confirm-title="Apply reviewed bookings" data-a-confirm-ok="Apply">@csrf<input type="hidden" name="action" value="apply"><button class="a-btn a-btn--outline a-btn--sm">Apply reviewed bookings to inventory</button></form>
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
                <form method="POST" action="{{ route('admin.accommodation.review.action', $event) }}" style="margin-top:14px" data-a-confirm="Pause new stay sales? Nothing is deleted. With the box ticked the old products are reopened only if no stay is booked, held or awaiting payment (they have no stock limit)." data-a-confirm-title="Pause / roll back" data-a-confirm-ok="Pause">
                    @csrf <input type="hidden" name="action" value="rollback">
                    <label class="form-check"><input class="form-check-input" type="checkbox" name="reopen_legacy" value="1"> Also reopen the old After Hours products (only possible while no stay is booked, held or awaiting payment)</label>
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
