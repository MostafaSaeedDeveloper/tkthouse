{{-- One accommodation stay, exactly as sold. Expects $stay: [period_name, check_in_at, check_out_at, nights, guests?]. $compact for one line. --}}
@php
    $in = \Illuminate\Support\Carbon::parse($stay['check_in_at'])->timezone(config('app.timezone'));
    $out = \Illuminate\Support\Carbon::parse($stay['check_out_at'])->timezone(config('app.timezone'));
    $nights = (int) ($stay['nights'] ?? 0);
    $guests = $stay['guests'] ?? \App\Models\EventTicket::formatGuests($stay['minimum_guests'] ?? null, $stay['maximum_guests'] ?? null);
@endphp
@if(! empty($compact))
    <span class="tkt-stay-inline">{{ $stay['period_name'] }} · {{ $in->format('j M, g:i A') }} → {{ $out->format('j M, g:i A') }} · {{ $nights }} {{ \Illuminate\Support\Str::plural('night', $nights) }}@if($guests) · {{ $guests }}@endif</span>
@else
    <div class="tkt-stay">
        <div class="tkt-stay__head"><span class="tkt-stay__period">{{ $stay['period_name'] }}</span><span class="tkt-stay__nights">{{ $nights }} {{ \Illuminate\Support\Str::plural('night', $nights) }}@if($guests) · {{ $guests }}@endif</span></div>
        <div class="tkt-stay__grid">
            <div><small>Check-in</small><b>{{ $in->format('l, j F Y') }}</b><span>{{ $in->format('g:i A') }}</span></div>
            <div><small>Check-out</small><b>{{ $out->format('l, j F Y') }}</b><span>{{ $out->format('g:i A') }}</span></div>
        </div>
    </div>
@endif
