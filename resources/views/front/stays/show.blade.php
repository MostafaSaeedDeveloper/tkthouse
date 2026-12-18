@extends('front.layout.app')

@section('title', $event->name.' · Accommodation')
@section('description', \Illuminate\Support\Str::limit(trim(preg_replace('/\s+/', ' ', strip_tags(\App\Support\SafeHtml::clean($event->description)))), 160, '…'))
@section('og_image', (string) ($event->event_banner_url ?: $event->cover_image_url))

@section('content')
@php
    $source = $event->sourceEvent;
    $fmt = fn ($dt, $f) => $dt ? $dt->format($f) : 'To be confirmed';
    $bookable = $open && $periods->isNotEmpty();
    $payload = [
        'checkout' => route('front.checkout'),
        'event' => $event->id,
        'periods' => $periods->map(fn ($p) => [
            'id' => $p->id, 'name' => $p->name, 'range' => $p->shortRangeLabel(), 'nights' => $p->nights(),
            'in' => $fmt($p->localStart(), 'j M Y, g:i A'), 'out' => $fmt($p->localEnd(), 'j M Y, g:i A'),
        ])->values(),
        'types' => $types->map(fn ($t) => ['id' => $t->id, 'name' => $t->name, 'max' => $t->maxPerOrder()])->values(),
        'cells' => $cells,
    ];
    $descriptionHtml = \App\Support\SafeHtml::clean($event->description);
    $terms = trim((string) $event->booking_terms);
@endphp

<div class="tkt-container tkt-stay" id="tktStay" data-selected="{{ $selected?->id }}">
    <nav class="tkt-stay__crumbs" aria-label="Breadcrumb">
        <ol>
            <li><a href="{{ route('front.events') }}">Events</a></li>
            @if($source && $source->slug && ! $source->isArchived())<li><a href="{{ route('front.events.show', $source->slug) }}">{{ $source->name }}</a></li>@endif
            <li aria-current="page">Accommodation</li>
        </ol>
    </nav>

    <header class="tkt-stay__head">
        <div class="tkt-stay__titlerow">
            <h1 class="tkt-stay__title">{{ $event->name }}</h1>
            <x-tkt.badge variant="primary">Accommodation</x-tkt.badge>
        </div>
        <ul class="tkt-stay__meta">
            @if($event->location)
                <li><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 10c0 7-9 13-9 13S3 17 3 10a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/></svg><span>{{ $event->location }}</span></li>
            @endif
            <li><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg><span>{{ $event->formatted_date_range }}</span></li>
        </ul>
    </header>

    <div class="tkt-stay__layout{{ $bookable ? '' : ' tkt-stay__layout--single' }}">
        <div class="tkt-stay__main">
            @if(! $bookable)
                <div class="tkt-closed">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/></svg>
                    <div>
                        <strong>Accommodation booking is not open.</strong>
                        <p class="tkt-text-muted" style="margin-top:2px">Please check again later.@if($source && $source->slug && ! $source->isArchived()) <a class="tkt-link" href="{{ route('front.events.show', $source->slug) }}">Back to {{ $source->name }}</a>@endif</p>
                    </div>
                </div>
            @else
                {{-- 1. Choose your stay --}}
                <section aria-labelledby="stayPeriodsTitle">
                    <h2 class="tkt-stay__h2" id="stayPeriodsTitle">1. Choose your stay</h2>
                    <div class="tkt-stay__periods" role="radiogroup" aria-labelledby="stayPeriodsTitle">
                        @foreach($periods as $p)
                            <label class="tkt-stay-period{{ $selected?->id === $p->id ? ' is-selected' : '' }}">
                                <input type="radio" name="stay_period" value="{{ $p->id }}" @checked($selected?->id === $p->id)>
                                <span class="tkt-stay-period__name">{{ $p->name }}</span>
                                <span class="tkt-stay-period__range">{{ $p->shortRangeLabel() }}</span>
                                <span class="tkt-stay-period__check" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="m5 12 5 5L20 7"/></svg></span>
                            </label>
                        @endforeach
                    </div>
                    <div class="tkt-stay__times" aria-live="polite">
                        <div><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/></svg><b>Check-in</b> <span data-stay-in>{{ $fmt($selected?->localStart(), 'j M Y, g:i A') }}</span></div>
                        <div><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/></svg><b>Check-out</b> <span data-stay-out>{{ $fmt($selected?->localEnd(), 'j M Y, g:i A') }}</span></div>
                    </div>
                    <p class="tkt-stay__note">All times are local ({{ $event->stayTimezone() }}).</p>
                </section>

                {{-- 2. Select accommodation --}}
                <section aria-labelledby="stayUnitsTitle" style="margin-top:24px">
                    <h2 class="tkt-stay__h2" id="stayUnitsTitle">2. Select accommodation</h2>
                    <div class="tkt-stay__units">
                        @foreach($types as $t)
                            @php $c = $cells[$selected?->id][$t->id] ?? null; $soldOut = ! $c || $c['free'] < 1; @endphp
                            <div class="tkt-stay-unit{{ $soldOut ? ' is-disabled' : '' }}" data-type="{{ $t->id }}">
                                <div class="tkt-stay-unit__info">
                                    <div class="tkt-stay-unit__name">{{ $t->name }}</div>
                                    @if($t->capacityLabel())
                                        <div class="tkt-stay-unit__cap"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/></svg>{{ $t->capacityLabel() }}</div>
                                    @endif
                                    @if($t->short_text)<div class="tkt-stay-unit__desc">{{ $t->short_text }}</div>@endif
                                    <div class="tkt-stay-unit__avail" data-avail>{{ ! $c ? 'Not available for this stay' : ($soldOut ? 'Fully booked' : 'Available') }}</div>
                                </div>
                                <div class="tkt-stay-unit__buy">
                                    <div class="tkt-stay-unit__price" data-price>{{ $c ? number_format($c['price'], 0).' EGP' : '—' }}</div>
                                    <div class="tkt-stepper" role="group" aria-label="Number of {{ $t->name }} units">
                                        <button type="button" data-step="-1" aria-label="Remove one {{ $t->name }}" disabled>−</button>
                                        <output aria-live="polite">0</output>
                                        <button type="button" data-step="1" aria-label="Add one {{ $t->name }}" @disabled($soldOut)>+</button>
                                    </div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                    <p class="tkt-stay__note">Prices are per unit for the selected stay, not per guest.</p>
                </section>
            @endif

            @if($descriptionHtml !== '' || $terms !== '')
                <section class="tkt-stay__about">
                    @if($descriptionHtml !== '')<div class="tkt-prose">{!! $descriptionHtml !!}</div>@endif
                    @if($terms !== '')<h2 class="tkt-stay__h3">Booking terms</h2><p class="tkt-stay__terms">{{ $terms }}</p>@endif
                </section>
            @endif
        </div>

        @if($bookable)
            <aside class="tkt-stay__aside" aria-label="Booking summary">
                <div class="tkt-card tkt-stay-sum" id="staySummary">
                    <h2 class="tkt-stay-sum__title">Booking summary</h2>
                    <div class="tkt-stay-sum__detail">
                        <dl class="tkt-stay-sum__meta">
                            <div><dt>Stay</dt><dd data-sum-stay>{{ $selected?->name }}@if($selected?->nights()) · {{ $selected->nights() }} {{ \Illuminate\Support\Str::plural('night', $selected->nights()) }}@endif</dd></div>
                            <div><dt>Check-in</dt><dd data-sum-in>{{ $fmt($selected?->localStart(), 'j M, g:i A') }}</dd></div>
                            <div><dt>Check-out</dt><dd data-sum-out>{{ $fmt($selected?->localEnd(), 'j M, g:i A') }}</dd></div>
                        </dl>
                        <div class="tkt-stay-sum__lines" data-sum-lines><p class="tkt-stay-sum__empty">No units selected</p></div>
                    </div>
                    <div class="tkt-stay-sum__bar">
                        <div class="tkt-stay-sum__total"><span data-sum-count>Total</span><b data-sum-total>0 EGP</b></div>
                        <a href="{{ route('front.checkout') }}" class="tkt-btn tkt-btn--primary tkt-btn--lg is-disabled" data-stay-checkout aria-disabled="true" tabindex="-1">
                            Continue to checkout
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
                        </a>
                    </div>
                    <p class="tkt-stay-sum__secure"><svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg> Secure checkout · fees and promo codes are confirmed at checkout</p>
                </div>
            </aside>
            <script type="application/json" id="tktStayData">@json($payload)</script>
        @endif
    </div>
</div>
@endsection
