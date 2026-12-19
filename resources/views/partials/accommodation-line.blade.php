{{-- Stay line for customer documents (tickets, emails, PDFs). Only items sold with a stay show it, so documents issued before are unchanged.
     Expects $item (OrderItem|null); optional $style for inline-styled emails and PDFs. --}}
@php $accStay = $item?->stay(); @endphp
@if($accStay)
    @php
        $accIn = \Illuminate\Support\Carbon::parse($accStay['check_in_at'])->timezone(config('app.timezone'));
        $accOut = \Illuminate\Support\Carbon::parse($accStay['check_out_at'])->timezone(config('app.timezone'));
        $accNights = (int) ($accStay['nights'] ?? 0);
        $accGuests = \App\Models\EventTicket::formatGuests($accStay['minimum_guests'] ?? null, $accStay['maximum_guests'] ?? null);
    @endphp
    <div class="tkt-stay-inline" @isset($style) style="{{ $style }}" @endisset>
        <strong>Accommodation</strong> · {{ $accStay['period_name'] }} · Check-in {{ $accIn->format('D j M Y, g:i A') }} · Check-out {{ $accOut->format('D j M Y, g:i A') }} · {{ $accNights }} {{ \Illuminate\Support\Str::plural('night', $accNights) }}@if($accGuests) · {{ $accGuests }}@endif
    </div>
@endif
