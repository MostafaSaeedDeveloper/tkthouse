@extends('admin.master')
@section('title', 'Deletion request '.$deletion->reference())

@section('content')
@php
    use App\Enums\AccountDeletionStatus as S;
    $me = auth()->user();
    $isReviewer = $deletion->status === S::InReview && (int) $deletion->reviewer_id === (int) $me->id;
    $blockers = $summary['blockers'] ?? [];
    $result = (array) ($deletion->result ?? []);
    $box = 'border:1px solid var(--a-line);border-radius:12px;padding:16px;display:grid;gap:10px;align-content:start;background:var(--a-surface)';
@endphp

<x-admin.page-header :title="'Deletion request '.$deletion->reference()" :subtitle="$deletion->sourceLabel().' · requested '.$deletion->created_at?->format('d M Y, H:i')" :crumbs="['Dashboard' => route('admin.dashboard'), 'Customers', 'Account deletion requests' => route('admin.account-deletions.index'), $deletion->reference()]">
    <x-admin.badge :variant="$deletion->status->badge()" dot>{{ $deletion->status->label() }}</x-admin.badge>
</x-admin.page-header>

<x-admin.flash />
@if($errors->any())<x-admin.alert type="danger">@foreach($errors->all() as $e)<div>{{ $e }}</div>@endforeach</x-admin.alert>@endif

@if($deletion->isOverdue())
    <x-admin.alert type="warning"><strong>Overdue.</strong> Open for more than {{ $days }} days. Complete it, or put it on hold with the reason so the customer knows what is happening.</x-admin.alert>
@endif
@if($deletion->isOnHold())
    <x-admin.alert type="info"><strong>On hold:</strong> {{ $deletion->hold_reason }}@if($deletion->follow_up_at) <span class="a-table__sub">· follow up {{ $deletion->follow_up_at->format('d M Y') }}</span>@endif</x-admin.alert>
@endif
@if($deletion->status === S::Rejected)
    <x-admin.alert type="danger"><strong>Closed without deletion:</strong> {{ \App\Models\AccountDeletionRequest::REJECTION_REASONS[$deletion->decision_code] ?? $deletion->decision_code }}. <div>{{ $deletion->decision_note }}</div>
        <div class="a-table__sub">The customer was told how to appeal or ask again. A new request can be made at any time.</div></x-admin.alert>
@endif
@if($deletion->status === S::Completed)
    <x-admin.alert type="success"><strong>Completed {{ $deletion->processed_at?->format('d M Y, H:i') }}.</strong> The account was anonymised and can no longer sign in; personal data was erased or anonymised as listed below. Orders and payments are kept, without the customer's personal data, for accounting and legal obligations.</x-admin.alert>
@endif

<div class="a-grid a-grid--main-side">
  <div>

    @if($canProcess && $deletion->isOpen())
    <x-admin.card title="Review" subtitle="Pending → In review → Completed. Only the reviewer can decide. Every action is recorded below.">
        @if($deletion->status === S::Pending)
            <form method="POST" action="{{ route('admin.account-deletions.start', $deletion) }}" data-a-loading>@csrf
                <p class="a-hint" style="margin:0 0 10px">Starting the review assigns the request to you, so no one else can act on it at the same time.</p>
                <button class="a-btn a-btn--primary" type="submit"><i class="fa fa-user-check" aria-hidden="true"></i> Start review</button>
            </form>
        @elseif(! $isReviewer)
            <x-admin.alert type="info"><strong>{{ $deletion->reviewer?->name ?? 'Another admin' }}</strong> is reviewing this request (since {{ $deletion->review_started_at?->format('d M Y, H:i') }}). Take it over only if they can't finish it.</x-admin.alert>
            <form method="POST" action="{{ route('admin.account-deletions.take-over', $deletion) }}" class="a-btn-group" data-a-confirm="Take over this request from {{ $deletion->reviewer?->name ?? 'the current reviewer' }}?" data-a-confirm-ok="Take over">@csrf
                <input class="form-control" name="note" placeholder="Why are you taking it over?" minlength="3" maxlength="2000" required aria-label="Reason for taking over">
                <button class="a-btn a-btn--outline" type="submit">Take over</button>
            </form>
        @else
            @if($blockers)
                <x-admin.alert type="warning"><strong>This account cannot be deleted yet.</strong>
                    <ul style="margin:6px 0 0;padding-inline-start:18px">@foreach($blockers as $b)<li>{{ $b['label'] }} ({{ $b['count'] }}@if($b['until']), until {{ \Illuminate\Support\Carbon::parse($b['until'])->format('d M Y') }}@endif)</li>@endforeach</ul>
                    <div style="margin-top:6px">Put the request on hold with the reason: the customer is e-mailed it. Do not cancel valid tickets or refunds to make deletion possible.</div>
                </x-admin.alert>
            @endif
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:16px;align-items:start">
                <form method="POST" action="{{ route('admin.account-deletions.complete', $deletion) }}" style="{{ $box }}" data-a-confirm="Delete this customer's personal data now? This cannot be undone." data-a-confirm-ok="Delete personal data">@csrf
                    <strong>Complete the deletion</strong>
                    <span class="a-hint">Erases or anonymises the customer's personal data (see “What happens to the data”), signs the account out everywhere and makes it unusable. Orders and payments are kept without personal data. The customer is e-mailed afterwards.</span>
                    <label class="form-check"><input class="form-check-input" type="checkbox" name="acknowledge" value="1" required @disabled($blockers)> <span class="form-check-label">I checked the account and there is no legal or operational reason to keep its personal data.</span></label>
                    <div class="a-field"><label class="form-label" for="dConfirm">Type <strong>{{ $deletion->reference() }}</strong> to confirm</label>
                        <input class="form-control" id="dConfirm" name="confirmation" autocomplete="off" required @disabled($blockers) pattern="{{ $deletion->reference() }}"></div>
                    <button class="a-btn a-btn--danger" type="submit" style="width:100%" @disabled($blockers)>Delete personal data and complete</button>
                </form>

                <div style="display:grid;gap:16px">
                    @if($deletion->isOnHold())
                        <form method="POST" action="{{ route('admin.account-deletions.clear-hold', $deletion) }}" style="{{ $box }}">@csrf
                            <strong>Hold</strong><span class="a-hint">Clear the hold once the reason no longer applies.</span>
                            <button class="a-btn a-btn--outline" type="submit">Clear hold</button>
                        </form>
                    @endif
                    <form method="POST" action="{{ route('admin.account-deletions.hold', $deletion) }}" style="{{ $box }}">@csrf
                        <strong>{{ $deletion->isOnHold() ? 'Update the hold' : 'Cannot be completed yet' }}</strong>
                        <span class="a-hint">The request stays open. The customer is e-mailed exactly what you write here, so keep it clear and free of internal details.</span>
                        <div class="a-field"><label class="form-label" for="dHold">Reason for the customer</label>
                            <textarea class="form-control" id="dHold" name="hold_reason" rows="3" minlength="3" maxlength="2000" required placeholder="e.g. You have tickets for an event on 20 March. We will delete your account after the event.">{{ old('hold_reason', $deletion->hold_reason) }}</textarea></div>
                        <div class="a-field"><label class="form-label" for="dFollow">Follow up on <span class="a-hint">(optional)</span></label>
                            <input class="form-control" type="date" id="dFollow" name="follow_up_at" min="{{ now()->addDay()->toDateString() }}" value="{{ old('follow_up_at', $deletion->follow_up_at?->toDateString() ?? ($blockers ? collect($blockers)->pluck('until')->filter()->max() : null)) }}"></div>
                        <button class="a-btn a-btn--outline" type="submit">Put on hold and tell the customer</button>
                    </form>
                    <form method="POST" action="{{ route('admin.account-deletions.reject', $deletion) }}" style="{{ $box }}" data-a-confirm="Close this request WITHOUT deleting the account? The customer is e-mailed your explanation." data-a-confirm-ok="Close without deletion">@csrf
                        <strong>Close without deletion</strong>
                        <span class="a-hint">Only for one of these documented reasons. Deletion is a customer right, not a favour: if the problem is temporary, put the request on hold instead.</span>
                        <div class="a-field"><label class="form-label" for="dCode">Reason</label>
                            <select class="form-select" id="dCode" name="decision_code" required>
                                <option value="">Choose…</option>
                                @foreach(\App\Models\AccountDeletionRequest::REJECTION_REASONS as $code => $label)<option value="{{ $code }}" @selected(old('decision_code') === $code)>{{ $label }}</option>@endforeach
                            </select></div>
                        <div class="a-field"><label class="form-label" for="dNote">Explanation for the customer</label>
                            <textarea class="form-control" id="dNote" name="decision_note" rows="3" minlength="20" maxlength="2000" required>{{ old('decision_note') }}</textarea></div>
                        <button class="a-btn a-btn--outline" type="submit">Close without deletion</button>
                    </form>
                </div>
            </div>
        @endif
    </x-admin.card>
    @endif

    @if($summary)
    <x-admin.card title="Account impact" subtitle="What this account holds now. Payment credentials, tokens and codes are never shown.">
        <div class="a-grid a-grid--4">
            <x-admin.kpi label="Orders" :value="$summary['orders_total']" icon="fa-receipt" :hint="$summary['orders_paid'].' paid'" />
            <x-admin.kpi label="Tickets" :value="$summary['tickets_total']" icon="fa-ticket" :hint="$summary['holder_elsewhere'] ? $summary['holder_elsewhere'].' more held on others’ orders' : null" />
            <x-admin.kpi label="Payments" :value="$summary['payments']->count()" icon="fa-credit-card" :hint="$summary['refunds']->count().' refunds'" />
            <x-admin.kpi label="Signed-in devices" :value="$summary['devices']" icon="fa-mobile-screen" :hint="$summary['app_tokens'].' app sessions'" />
        </div>
        @if($blockers)
            <h3 class="a-hint" style="margin:14px 0 6px;text-transform:uppercase;font-weight:600">Blocking completion</h3>
            <ul style="margin:0;padding-inline-start:18px">@foreach($blockers as $b)<li><strong>{{ str_replace('_', ' ', ucfirst($b['code'])) }}</strong> · {{ $b['count'] }}@if($b['until']) · until {{ \Illuminate\Support\Carbon::parse($b['until'])->format('d M Y') }}@endif — <span class="a-table__sub">{{ $b['label'] }}</span></li>@endforeach</ul>
        @else
            <p class="a-hint" style="margin:14px 0 0"><i class="fa fa-circle-check" aria-hidden="true"></i> No upcoming tickets, open orders or refunds in progress.</p>
        @endif
    </x-admin.card>

    @if($summary['orders']->isNotEmpty())
    <x-admin.card flush title="Orders (kept as financial records)" :subtitle="$summary['orders_total'].' total'">
        <x-admin.table stack caption="Orders">
            <thead><tr><th scope="col">Order</th><th scope="col">Status</th><th scope="col" class="a-num">Total</th><th scope="col">Invoice</th><th scope="col">Date</th></tr></thead>
            <tbody>@foreach($summary['orders'] as $o)<tr>
                <td data-label="Order">@if($me->can('orders.view') && ! $o->deleted_at)<a href="{{ route('admin.orders.show', $o->id) }}">#{{ $o->order_number }}</a>@else #{{ $o->order_number }}@endif</td>
                <td data-label="Status">{{ str_replace('_', ' ', $o->status) }}{{ $o->deleted_at ? ' (deleted)' : '' }}</td>
                <td data-label="Total" class="a-num">{{ number_format((float) $o->total_amount, 2) }}</td>
                <td data-label="Invoice">{{ $o->invoice_number ?: '—' }}</td>
                <td data-label="Date">{{ \Illuminate\Support\Carbon::parse($o->created_at)->format('d M Y') }}</td>
            </tr>@endforeach</tbody>
        </x-admin.table>
    </x-admin.card>
    @endif

    @if($summary['payments']->isNotEmpty() || $summary['refunds']->isNotEmpty())
    <x-admin.card flush title="Payments and refunds (kept, without personal data)">
        <x-admin.table stack caption="Payments and refunds">
            <thead><tr><th scope="col">Type</th><th scope="col">Order</th><th scope="col">Method</th><th scope="col" class="a-num">Amount</th><th scope="col">Status</th><th scope="col">Date</th></tr></thead>
            <tbody>
            @foreach($summary['payments'] as $p)<tr><td data-label="Type">Payment</td><td data-label="Order">{{ $p->order_id }}</td><td data-label="Method">{{ $p->provider }} {{ $p->method_code }}</td><td data-label="Amount" class="a-num">{{ number_format((float) $p->amount, 2) }} {{ $p->currency }}</td><td data-label="Status">{{ $p->status }}</td><td data-label="Date">{{ \Illuminate\Support\Carbon::parse($p->created_at)->format('d M Y') }}</td></tr>@endforeach
            @foreach($summary['refunds'] as $rf)<tr><td data-label="Type">Refund</td><td data-label="Order">{{ $rf->order_id }}</td><td data-label="Method">—</td><td data-label="Amount" class="a-num">{{ \App\Models\PaymentRefund::minorToDecimal((int) $rf->amount_minor) }} {{ $rf->currency }}</td><td data-label="Status">{{ $rf->status }}{{ $rf->awaiting_approval ? ' (awaiting approval)' : '' }}</td><td data-label="Date">{{ \Illuminate\Support\Carbon::parse($rf->created_at)->format('d M Y') }}</td></tr>@endforeach
            </tbody>
        </x-admin.table>
    </x-admin.card>
    @endif
    @endif

    @if($deletion->status === S::Completed && $result)
    <x-admin.card title="Processing result">
        <dl class="a-kv">
            @foreach([
                'account' => 'Login account', 'app_tokens_deleted' => 'App sessions deleted', 'devices_deleted' => 'Push devices deleted',
                'web_sessions_deleted' => 'Web sessions deleted', 'customers_anonymised' => 'Checkout customer records anonymised',
                'holders_anonymised' => 'Ticket holder details anonymised', 'records_redacted' => 'Retained records with personal data removed',
                'orders_retained' => 'Orders kept (financial records)', 'payments_retained' => 'Payments kept (financial records)',
            ] as $k => $label)
                @isset($result[$k])<div><dt>{{ $label }}</dt><dd>{{ $result[$k] }}</dd></div>@endisset
            @endforeach
        </dl>
    </x-admin.card>
    @endif

    <x-admin.card title="What happens to the data" subtitle="Applied on completion. Retention periods follow the law and the company's records policy.">
        <ul style="list-style:none;margin:0;padding:0;display:grid;gap:12px">
            @foreach($matrix as $row)
                <li style="display:grid;grid-template-columns:minmax(0,1fr) auto;gap:4px 12px;padding-bottom:12px;border-bottom:1px solid var(--a-line)">
                    <strong style="min-width:0">{{ $row['data'] }}</strong>
                    <x-admin.badge :variant="str_starts_with($row['action'], 'retain') ? 'info' : (str_starts_with($row['action'], 'delete') ? 'danger' : 'warning')">{{ $row['action'] }}</x-admin.badge>
                    <span class="a-table__sub" style="grid-column:1/-1">{{ $row['where'] }}</span>
                    <span style="grid-column:1/-1">{{ $row['why'] }}</span>
                </li>
            @endforeach
        </ul>
    </x-admin.card>

    <x-admin.card title="History" subtitle="Every action on this request. Newest first.">
        @if($canProcess && $deletion->isOpen())
            <form method="POST" action="{{ route('admin.account-deletions.note', $deletion) }}" class="a-btn-group" style="margin-bottom:14px">@csrf
                <input class="form-control" name="note" placeholder="Internal note (not sent to the customer)" minlength="3" maxlength="2000" required aria-label="Internal note">
                <button class="a-btn a-btn--outline" type="submit">Add note</button>
            </form>
        @endif
        <div style="display:grid">
            @foreach($deletion->events->reverse() as $ev)
                <div style="display:grid;grid-template-columns:12px 1fr;gap:12px;padding-bottom:14px;position:relative">
                    <span style="width:10px;height:10px;border-radius:50%;background:var(--a-yellow);margin-top:5px;box-shadow:0 0 0 3px var(--a-surface)"></span>
                    @unless($loop->last)<span style="position:absolute;left:4.5px;top:17px;bottom:0;width:1px;background:var(--a-line)"></span>@endunless
                    <div style="min-width:0">
                        <div style="display:flex;gap:8px;justify-content:space-between;flex-wrap:wrap"><strong>{{ $ev->label() }}</strong><span class="a-table__sub">{{ $ev->created_at?->format('d M Y, H:i') }}</span></div>
                        <div class="a-table__sub">{{ $ev->actor?->name ?? ucfirst($ev->actor_type) }}@if($ev->from_status && $ev->to_status) · {{ $ev->from_status }} → {{ $ev->to_status }}@endif @if(data_get($ev->meta, 'kind')) · {{ str_replace('_', ' ', data_get($ev->meta, 'kind')) }} e-mail @endif</div>
                        @if($ev->note)<div style="margin-top:2px;white-space:pre-line">{{ $ev->note }}</div>@endif
                    </div>
                </div>
            @endforeach
        </div>
    </x-admin.card>
  </div>

  <div>
    <x-admin.card title="Request">
        <dl class="a-kv">
            <div><dt>Reference</dt><dd>{{ $deletion->reference() }}</dd></div>
            <div><dt>Status</dt><dd><x-admin.badge :variant="$deletion->status->badge()" dot>{{ $deletion->status->label() }}</x-admin.badge>@if($deletion->isOnHold()) <span class="a-table__sub">on hold</span>@endif</dd></div>
            <div><dt>Source</dt><dd>{{ $deletion->sourceLabel() }}</dd></div>
            <div><dt>Verified by</dt><dd>{{ match ($deletion->verification) { 'email_code' => 'E-mail code (website)', 'app_session' => 'Signed-in app session', default => '—' } }}</dd></div>
            <div><dt>Language</dt><dd>{{ $deletion->locale === 'ar' ? 'Arabic' : 'English' }}</dd></div>
            <div><dt>Requested</dt><dd>{{ $deletion->created_at?->format('d M Y, H:i') }} <span class="a-table__sub">({{ $deletion->created_at?->diffForHumans() }})</span></dd></div>
            <div><dt>Reviewer</dt><dd>{{ $deletion->reviewer?->name ?? '—' }}@if($deletion->review_started_at) <span class="a-table__sub">since {{ $deletion->review_started_at->format('d M Y, H:i') }}</span>@endif</dd></div>
            @if($deletion->decider)<div><dt>Decided by</dt><dd>{{ $deletion->decider->name }}</dd></div>@endif
            @if($deletion->processed_at)<div><dt>Closed</dt><dd>{{ $deletion->processed_at->format('d M Y, H:i') }}</dd></div>@endif
            <div><dt>Customer last e-mailed</dt><dd>{{ $deletion->customer_notified_at?->format('d M Y, H:i') ?? '—' }}</dd></div>
            @if($deletion->reason)<div><dt>Customer's reason</dt><dd style="white-space:pre-line">{{ $deletion->reason }}</dd></div>@endif
        </dl>
    </x-admin.card>

    <x-admin.card title="Customer">
        @if($deletion->status === S::Completed)
            <p class="a-hint" style="margin:0">Personal data was deleted. Only the masked address <strong>{{ $deletion->email }}</strong> remains, so a repeat request can be recognised.</p>
        @else
            <dl class="a-kv">
                <div><dt>Name</dt><dd>{{ $deletion->user?->name ?? '—' }}</dd></div>
                <div><dt>E-mail</dt><dd class="a-wrap">{{ $deletion->user?->email ?? $deletion->email }}</dd></div>
                <div><dt>E-mail verified</dt><dd>{{ $deletion->user?->email_verified_at ? 'Yes' : 'No' }}</dd></div>
                <div><dt>Account</dt><dd>@if(! $deletion->user)<span class="a-muted">No longer exists</span>@elseif($deletion->user->is_active === false)<x-admin.badge variant="danger">Disabled</x-admin.badge>@else<x-admin.badge variant="success">Active</x-admin.badge> <span class="a-table__sub">signed out everywhere when the request was made</span>@endif</dd></div>
                <div><dt>Customer since</dt><dd>{{ $deletion->user?->created_at?->format('d M Y') ?? '—' }}</dd></div>
            </dl>
        @endif
    </x-admin.card>
  </div>
</div>
@endsection
