{{-- Stay reservations of an order (customer-facing). Shows snapshots only: never live listing data. --}}
<div class="tkt-staylist">
    @foreach($stays as $r)
        <div class="tkt-tkt tkt-stayrow">
            <div class="tkt-tkt__info">
                <div class="tkt-tkt__name">{{ $r->snap('unit_type_name') }} · {{ $r->snap('period_name') }}</div>
                <div class="tkt-tkt__meta">
                    Check-in {{ \App\Support\StayFormat::local($r->snap('local_check_in')) }}<br>
                    Check-out {{ \App\Support\StayFormat::local($r->snap('local_check_out')) }}<br>
                    @if(in_array($r->status, \App\Models\StayReservation::COMMITTED, true))Ref {{ $r->booking_reference }}@endif
                </div>
            </div>
            @php
                $variant = match ($r->status) {
                    'confirmed', 'checked_in', 'checked_out' => 'success',
                    'held' => 'warning',
                    'conflict' => 'warning',
                    default => 'danger',
                };
                $label = match ($r->status) {
                    'held' => 'Held for payment',
                    'conflict' => 'Being reviewed',
                    default => $r->statusLabel(),
                };
            @endphp
            <x-tkt.badge :variant="$variant" :dot="true">{{ $label }}</x-tkt.badge>
        </div>
    @endforeach
    @if($stays->contains('status', 'conflict'))
        <div class="tkt-alert tkt-alert--info" style="text-align:left">Your payment is recorded. Our team is confirming your unit and will contact you; your voucher follows as soon as it is confirmed.</div>
    @endif
    @if($voucherUrl)
        <a class="tkt-btn tkt-btn--primary tkt-btn--block" style="margin-top:12px" href="{{ $voucherUrl }}">Download stay voucher (PDF)</a>
    @endif
</div>
