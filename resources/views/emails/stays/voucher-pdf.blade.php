<!doctype html>
<html><head><meta charset="utf-8"><title>Stay voucher {{ $order->order_number }}</title>
<style>
  @page { margin: 28px; }
  body { font-family: DejaVu Sans, sans-serif; color:#111; font-size:12px; }
  .head { background:#111; color:#fff; padding:14px 18px; border-radius:8px 8px 0 0; }
  .head b { color:#FFD200; font-size:18px; }
  .head span { float:right; font-size:11px; letter-spacing:1px; text-transform:uppercase; color:#FFD200; margin-top:4px; }
  .card { border:1px solid #ddd; border-top:0; border-radius:0 0 8px 8px; padding:16px 18px; margin-bottom:18px; page-break-inside:avoid; }
  .ref { font-size:11px; letter-spacing:1px; color:#666; text-transform:uppercase; }
  .title { font-size:20px; font-weight:bold; margin:4px 0; }
  .meta { color:#444; margin-bottom:10px; }
  table.t { width:100%; border-collapse:collapse; }
  table.t td { vertical-align:top; padding:4px 0; }
  .lbl { font-size:10px; letter-spacing:1px; color:#666; text-transform:uppercase; }
  .val { font-size:14px; font-weight:bold; }
  .badge { display:inline-block; background:#e7f7ec; color:#16733a; border-radius:12px; padding:2px 10px; font-size:11px; }
  .qr { text-align:center; border-left:1px dashed #bbb; padding-left:14px; width:170px; }
  .note { color:#666; font-size:10px; }
</style></head>
<body>
@foreach($rows as $r)
  <div class="head"><b>tkthouse</b> &nbsp; Accommodation voucher <span>Stay</span></div>
  <div class="card">
    <table class="t"><tr>
      <td>
        <div class="ref">Stay / {{ $r->booking_reference }} &nbsp; <span class="badge">{{ $r->statusLabel() }}</span></div>
        <div class="title">{{ $r->snap('venue') ?: $r->snap('event_name') }}</div>
        <div class="meta">1 × {{ $r->snap('unit_type_name') }}@if($r->snap('capacity')) · {{ $r->snap('capacity') }}@endif · {{ $r->snap('period_name') }}</div>
        <table class="t"><tr>
          <td><div class="lbl">Check-in</div><div class="val">{{ \App\Support\StayFormat::local($r->snap('local_check_in'), 'j M Y') }}</div><div>{{ \App\Support\StayFormat::local($r->snap('local_check_in'), 'g:i A') }}</div></td>
          <td><div class="lbl">Check-out</div><div class="val">{{ \App\Support\StayFormat::local($r->snap('local_check_out'), 'j M Y') }}</div><div>{{ \App\Support\StayFormat::local($r->snap('local_check_out'), 'g:i A') }}</div></td>
        </tr></table>
        <p class="meta" style="margin-top:10px">Guest: {{ $order->customer?->full_name }} · Order #{{ $order->order_number }}@if($r->unit) · Unit {{ $r->unit->code }}@endif</p>
        @if($r->snap('booking_terms'))<p class="note">{{ $r->snap('booking_terms') }}</p>@endif
        <p class="note">Times are local ({{ $r->snap('timezone') }}). Reservation document — not an event entry ticket.</p>
      </td>
      <td class="qr">
        @if($qr[$r->id] ?? null)<img src="{{ $qr[$r->id] }}" width="140" height="140" alt="">@endif
        <div style="font-weight:bold;margin-top:6px">{{ $r->booking_reference }}</div>
        <div class="note">Booking QR · staff use only</div>
      </td>
    </tr></table>
  </div>
@endforeach
</body></html>
