@extends('emails.layouts.base', [
  'title' => __('account_deletion.mail.'.$kind.'.subject'),
  'heroIcon' => ['received' => '📨', 'completed' => '✔️', 'on_hold' => '⏳', 'rejected' => 'ℹ️'][$kind],
  'heroTitle' => __('account_deletion.mail.'.$kind.'.title'),
  'footerText' => __('account_deletion.mail.footer'),
])

@section('content')
  <p class="ep">{{ __('account_deletion.mail.greeting') }}</p>

  <p class="ep">{{ __('account_deletion.mail.'.$kind.'.intro') }}</p>

  @if($explanation)
    <div class="ealert gold">{{ $explanation }}</div>
  @endif

  @if($kind === 'received')
    <p class="ep">{{ __('account_deletion.mail.received.next') }}</p>
    @if($timeframeDays)
      <p class="ep">{{ __('account_deletion.mail.received.timeframe', ['days' => $timeframeDays]) }}</p>
    @endif
    <p class="ep">{{ __('account_deletion.mail.received.retained') }}</p>
  @elseif($kind === 'completed')
    <p class="ep">{{ __('account_deletion.mail.completed.retained') }}</p>
    <p class="ep">{{ __('account_deletion.mail.completed.scope') }}</p>
    <p class="ep">{{ __('account_deletion.mail.completed.new_account') }}</p>
  @elseif($kind === 'on_hold')
    @if($followUp)
      <p class="ep">{{ __('account_deletion.mail.on_hold.follow_up', ['date' => $followUp]) }}</p>
    @endif
    <p class="ep">{{ __('account_deletion.mail.on_hold.next') }}</p>
  @elseif($kind === 'rejected')
    <p class="ep">{{ __('account_deletion.mail.rejected.appeal') }}</p>
  @endif

  <p class="ep ep-sm">{{ __('account_deletion.mail.reference', ['reference' => $reference]) }}</p>
  <p class="ep ep-sm">
    {{ __('account_deletion.mail.contact') }}
    @if($contactEmail) <a href="mailto:{{ $contactEmail }}">{{ $contactEmail }}</a> · @endif
    <a href="{{ $contactUrl }}">{{ $contactUrl }}</a>
  </p>
  <p class="ep ep-sm">{{ __('account_deletion.mail.not_you') }}</p>
@endsection
