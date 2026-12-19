{{-- Accommodation panel of the event page: Step A picks one fixed stay, Step B picks units. Prices are per whole stay.
     The data island is what tkt-booking.js reads; checkout re-validates everything on the server. --}}
@php
    $periodMap = collect($acc['periods'])->keyBy('id');
@endphp
<div class="tkt-acc{{ $bothPanels ? ' tkt-seg__panel' : '' }}" @if($bothPanels) id="panelStay" role="tabpanel" aria-labelledby="segStay" data-seg-panel="stay" hidden @endif data-acc>
    <script type="application/json" data-acc-data>@json(['periods' => $acc['periods'], 'tickets' => $acc['tickets'], 'limitedAt' => \App\Services\Accommodation\AccommodationStorefront::LIMITED_AT])</script>

    <div class="tkt-acc__step">
        <h3 class="tkt-acc__title" id="accStayTitle"><span class="tkt-acc__num" aria-hidden="true">1</span>Choose your stay</h3>
        <div class="tkt-stays" role="radiogroup" aria-labelledby="accStayTitle" data-acc-stays>
            @foreach($acc['periods'] as $period)
                @php $in = $accDays($period['check_in_at']); $out = $accDays($period['check_out_at']); @endphp
                <button type="button" class="tkt-staycard{{ $period['available'] ? '' : ' is-full' }}" role="radio" aria-checked="false"
                        data-acc-period="{{ $period['id'] }}" @if($loop->first) tabindex="0" @else tabindex="-1" @endif
                        aria-label="{{ $period['name'] }}, {{ $period['nights'] }} {{ \Illuminate\Support\Str::plural('night', $period['nights']) }}, check-in {{ $in->format('l j F, g:i A') }}, check-out {{ $out->format('l j F, g:i A') }}{{ $period['available'] ? '' : ', fully booked' }}">
                    <span class="tkt-staycard__top">
                        <span class="tkt-staycard__name">{{ $period['name'] }}</span>
                        <span class="tkt-staycard__nights">{{ $period['nights'] }} {{ \Illuminate\Support\Str::plural('night', $period['nights']) }}</span>
                    </span>
                    <span class="tkt-staycard__dates">
                        <span><small>Check-in</small><b>{{ $in->format('D j M') }}</b><i>{{ $in->format('g:i A') }}</i></span>
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
                        <span><small>Check-out</small><b>{{ $out->format('D j M') }}</b><i>{{ $out->format('g:i A') }}</i></span>
                    </span>
                    <span class="tkt-staycard__foot">
                        @if($period['available'])
                            <span>From <b>{{ number_format($period['from'], 0) }} EGP</b> per stay</span>
                        @else
                            <span class="tkt-staycard__full">Fully booked</span>
                        @endif
                        <span class="tkt-staycard__check" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="m5 12 5 5 9-10"/></svg></span>
                    </span>
                </button>
            @endforeach
        </div>
    </div>

    <div class="tkt-acc__step">
        <h3 class="tkt-acc__title"><span class="tkt-acc__num" aria-hidden="true">2</span>Choose accommodation</h3>
        <p class="tkt-acc__hint" data-acc-hint>Select a stay above to see prices and availability.</p>
        <div class="tkt-acc__notice" data-acc-notice role="status" aria-live="polite" hidden></div>
        <div class="tkt-accunits" data-acc-units>
            @foreach($acc['tickets'] as $ticket)
                <div class="tkt-accunit is-waiting" data-acc-ticket="{{ $ticket['id'] }}" data-ticket="{{ $ticket['name'] }}">
                    <div class="tkt-accunit__icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3 20 12 4l9 16z"/><path d="M12 4v16M9 20l3-5 3 5"/></svg>
                    </div>
                    <div class="tkt-accunit__info">
                        @if($ticket['label'] !== '')<x-tkt.badge variant="primary" class="tkt-ticket__label">{{ $ticket['label'] }}</x-tkt.badge>@endif
                        <div class="tkt-accunit__name">{{ $ticket['name'] }}</div>
                        <div class="tkt-accunit__meta">
                            @if($ticket['guests'])<span class="tkt-accunit__guests"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/></svg>{{ $ticket['guests'] }}</span>@endif
                            <span>Max {{ $ticket['max'] }} per order</span>
                        </div>
                        @if($ticket['description'] !== '')<div class="tkt-accunit__desc">{{ $ticket['description'] }}</div>@endif
                    </div>
                    <div class="tkt-accunit__side">
                        <div class="tkt-accunit__price" data-acc-price>
                            <span class="tkt-accunit__from">From</span> {{ number_format($ticket['from'], 0) }} <small>EGP</small>
                        </div>
                        <div class="tkt-accunit__per">per stay · whole unit</div>
                        <div class="tkt-accunit__state" data-acc-state></div>
                        <div class="tkt-stepper" role="group" aria-label="Units of {{ $ticket['name'] }}">
                            <button type="button" data-step="-1" aria-label="Fewer {{ $ticket['name'] }}" disabled>−</button>
                            <output aria-live="polite">0</output>
                            <button type="button" data-step="1" aria-label="More {{ $ticket['name'] }}" disabled>+</button>
                        </div>
                    </div>
                </div>
            @endforeach
        </div>
        <p class="tkt-acc__foot">Prices are for the whole stay, not per night. One booking holder per unit. Accommodation does not include festival admission.</p>
    </div>
</div>
