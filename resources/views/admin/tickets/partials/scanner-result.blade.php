@isset($ticket)
  @php
    $initials = collect(explode(' ', (string)($ticket->holder_name ?: 'NA')))
      ->filter()->map(fn($p) => mb_substr($p,0,1))->take(2)->implode('');
    $refunded = $ticket->isRefundCanceled();
    $att = app(\App\Services\ScannerAttendance::class)->summary($ticket);
    $statusClass = $refunded ? 'refunded' : ($att['state'] === 'canceled' ? 'canceled' : $att['state']);
    $statusLabel = __('scanner.state.'.$att['state']);
    $fmt = fn ($d) => \App\Services\ScannerAttendance::display($d);
  @endphp

  <div class="sc-result {{ $refunded ? 'sc-result--refunded' : '' }}">
    @if($refunded)
      <div class="sc-refund-banner" role="alert">
        <i class="fa fa-ban" aria-hidden="true"></i>
        <div>
          <strong>REFUNDED / CANCELED</strong>
          <span>{{ $ticket->refundCancellationText() }}</span>
          @if($ticket->canceled_at)<small>Canceled {{ $ticket->canceled_at->format('d M Y, H:i') }}</small>@endif
        </div>
      </div>
    @endif
    <div class="sc-result-header">
      <div class="sc-result-title">{{ $att['state'] === 'canceled' ? __('scanner.state.canceled') : 'Ticket Found' }}</div>
      <span class="sc-status {{ $statusClass }}">
        @if($att['state'] === 'inside')
          <i class="fa fa-circle-check"></i>
        @elseif($att['state'] === 'canceled')
          <i class="fa fa-circle-xmark"></i>
        @else
          <i class="fa fa-clock"></i>
        @endif
        {{ $statusLabel }}
      </span>
    </div>

    <div class="sc-holder">
      <div class="sc-avatar">{{ $initials ?: 'NA' }}</div>
      <div>
        <div class="sc-holder-name">{{ $ticket->holder_name ?: 'Unknown' }}</div>
        <div class="sc-holder-email">{{ $ticket->holder_email ?: '-' }}</div>
        @if($ticket->holder_phone)
          <div class="sc-holder-phone"><i class="fa fa-phone" style="font-size:10px;margin-right:4px;"></i>{{ $ticket->holder_phone }}</div>
        @endif
      </div>
    </div>

    <div class="sc-info">
      <div class="sc-info-row">
        <span class="sc-info-label">Ticket #</span>
        <span class="sc-info-val" style="font-family:monospace;font-size:12px;">{{ $ticket->ticket_number }}</span>
      </div>
      <div class="sc-info-row">
        <span class="sc-info-label">Event</span>
        <span class="sc-info-val">{{ $ticket->eventLabel() ?: '-' }}</span>
      </div>
      <div class="sc-info-row">
        <span class="sc-info-label">Ticket Type</span>
        <span class="sc-info-val">{{ $ticket->ticketTypeLabel() ?: '-' }}</span>
      </div>
      <div class="sc-info-row">
        <span class="sc-info-label">Order #</span>
        <span class="sc-info-val">{{ $ticket->order?->order_number ?? '-' }}</span>
      </div>
      <div class="sc-info-row">
        <span class="sc-info-label">{{ __('scanner.validity') }}</span>
        <span class="sc-info-val" style="color:var({{ $att['valid'] ? '--green' : '--red' }});">{{ $att['valid'] ? __('scanner.valid') : __('scanner.invalid') }}</span>
      </div>
      @if($att['last_check_in'])
        <div class="sc-info-row">
          <span class="sc-info-label">{{ __('scanner.last_check_in') }}</span>
          <span class="sc-info-val" style="color:var(--green);"><bdi dir="ltr">{{ $fmt($att['last_check_in']) }}</bdi></span>
        </div>
      @endif
      @if(! is_null($att['total_check_ins']) && $att['total_check_ins'] > 0)
        <div class="sc-info-row">
          <span class="sc-info-label">{{ __('scanner.total_check_ins') }}</span>
          <span class="sc-info-val">{{ $att['total_check_ins'] }}</span>
        </div>
      @endif
      @if($att['last_reset'])
        <div class="sc-info-row">
          <span class="sc-info-label">{{ __('scanner.last_reset') }}</span>
          <span class="sc-info-val" style="color:var(--amber);"><bdi dir="ltr">{{ $fmt($att['last_reset']) }}</bdi></span>
        </div>
      @endif
    </div>

    @if($att['state'] === 'inside' && $att['last_check_in'])
      <div class="sc-prev-checkin" data-previous-check-in>
        <span>{{ __('scanner.previous_check_in') }}</span>
        <strong><bdi dir="ltr">{{ $fmt($att['last_check_in']) }}</bdi></strong>
        @if($att['last_check_in_by'])<small>{{ __('scanner.check_in_by') }} {{ $att['last_check_in_by'] }}</small>@endif
      </div>
    @endif

    <details class="sc-history" open data-entry-history>
      <summary>{{ __('scanner.entry_history') }}</summary>
      @if($att['history']->isEmpty())
        <div class="sc-h-empty">{{ __('scanner.no_history') }}</div>
      @else
        <ul>
          @foreach($att['history'] as $h)
            <li>
              <span><bdi dir="ltr">{{ $fmt($h['at']) }}</bdi></span>
              <span class="{{ ['check_in' => 'sc-h-in', 'reset' => 'sc-h-out'][$h['action']] ?? 'sc-h-na' }}">{{ __('scanner.'.$h['action']) }}</span>
              <span>{{ $h['staff'] ?: '—' }}@if($h['event']) · {{ $h['event'] }}@endif</span>
            </li>
          @endforeach
        </ul>
      @endif
    </details>

    @unless($refunded)
    <div class="sc-actions">
      @if($att['can_check_in'])
        <form method="POST" action="{{ route('admin.tickets.scanner.status', $ticket) }}" style="display:contents;">
          @csrf
          <button name="status" value="checked_in" class="sc-act-btn sc-act-checkin" type="submit"><i class="fa fa-circle-check"></i> {{ __('scanner.check_in_button') }}</button>
        </form>
      @endif
      @if($att['can_check_out'])
        <form method="POST" action="{{ route('admin.tickets.scanner.check-out', $ticket) }}" style="display:contents;" data-reset-form>
          @csrf
          <button class="sc-act-btn sc-act-checkout" type="button" data-check-out data-reset-open><i class="fa fa-right-from-bracket"></i> {{ __('scanner.check_out_button') }}</button>
          <div class="sc-modal" data-reset-modal hidden role="dialog" aria-modal="true" aria-labelledby="sc-reset-title">
            <div class="sc-modal-card">
              <h3 id="sc-reset-title">{{ __('scanner.confirm_title') }}</h3>
              <p>{{ __('scanner.confirm_text') }}</p>
              <div class="sc-modal-actions">
                <button type="button" class="sc-act-btn sc-act-view" data-reset-cancel>{{ __('scanner.confirm_cancel') }}</button>
                <button type="submit" class="sc-act-btn sc-act-checkout" data-reset-confirm>{{ __('scanner.confirm_ok') }}</button>
              </div>
            </div>
          </div>
        </form>
      @endif
    </div>
    @endunless

    <a href="{{ route('admin.tickets.scanner') }}" class="sc-act-btn sc-act-view sc-scan-another" data-scan-another="true">
      <i class="fa fa-qrcode"></i> Scan Another
    </a>
  </div>
@else
  <div class="sc-idle">
    <i class="fa fa-qrcode"></i>
    Scan a QR code or enter a ticket number above
  </div>
@endisset
