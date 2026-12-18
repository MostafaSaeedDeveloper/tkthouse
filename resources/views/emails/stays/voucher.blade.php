@php $money = fn ($n) => number_format((float) $n, 2).' EGP'; @endphp
@extends('emails.layouts.base', [
  'title' => 'Your stay is confirmed — TKT House',
  'heroIcon' => '🏕️',
  'heroTitle' => 'Your stay is confirmed',
  'heroText' => 'Your accommodation voucher is attached. Show it at the accommodation desk.',
  'footerText' => 'This email was sent because your accommodation booking was confirmed on TKT House.',
])

@section('content')
  <p class="ep">Hi <strong>{{ $order->customer->full_name ?: 'Guest' }}</strong>,</p>
  <p class="ep">Order <strong>#{{ $order->order_number }}</strong> is paid and your stay is confirmed.</p>

  @php
    $lbl = 'padding:11px 0 11px 18px;font-size:11px;letter-spacing:.6px;text-transform:uppercase;color:#8a8aa3;vertical-align:top;border-bottom:1px solid #26263a;';
    $val = 'padding:11px 18px 11px 12px;font-size:14px;color:#dddde8;text-align:right;vertical-align:top;border-bottom:1px solid #26263a;';
  @endphp
  @foreach($reservations as $r)
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#15151e;border:1px solid #26263a;border-radius:10px;border-collapse:separate;margin:16px 0;">
      <tr><td style="{{ $lbl }}" width="42%">Booking reference</td><td style="{{ $val }}color:#f5b800;font-weight:700;">{{ $r->booking_reference }}</td></tr>
      <tr><td style="{{ $lbl }}">Stay</td><td style="{{ $val }}">{{ $r->snap('unit_type_name') }} · {{ $r->snap('period_name') }}@if($r->snap('capacity')) · {{ $r->snap('capacity') }}@endif</td></tr>
      <tr><td style="{{ $lbl }}">Venue</td><td style="{{ $val }}">{{ $r->snap('venue') ?: $r->snap('event_name') }}</td></tr>
      <tr><td style="{{ $lbl }}">Check-in</td><td style="{{ $val }}">{{ \App\Support\StayFormat::local($r->snap('local_check_in')) }}</td></tr>
      <tr><td style="{{ $lbl }}">Check-out</td><td style="{{ $val }}">{{ \App\Support\StayFormat::local($r->snap('local_check_out')) }}</td></tr>
    </table>
  @endforeach
  <p class="ep" style="font-size:12px;color:#8a8aa3;">All times are local time ({{ $reservations->first()?->snap('timezone') ?? 'Africa/Cairo' }}). This voucher is a reservation document, not an event entry ticket.</p>

  @if($invoice)
    <p class="ep">Total paid: <strong>{{ $money($invoice['total']) }}</strong> · Invoice {{ $order->invoice_number }}</p>
  @endif

  <div class="ealert green">Attached: your stay voucher (PDF) and your invoice. You can also find them in your TKT House account under My Orders.</div>
@endsection
