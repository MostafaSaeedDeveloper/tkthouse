@extends('front.layout.app')

@php
    $t = fn (string $key, array $replace = []) => __('account_deletion.page.'.$key, $replace, $locale);
    $rtl = $locale === 'ar';
    $langField = $rtl ? '<input type="hidden" name="lang" value="ar">' : '';
@endphp

@section('title', $t('title'))

@section('content')
<section class="tkt-container tkt-auth-page">
    <div class="tkt-auth-card" lang="{{ $locale }}" dir="{{ $rtl ? 'rtl' : 'ltr' }}">
        <div class="tkt-auth-card__body">
            <div class="tkt-auth__heading">
                <p style="margin:0 0 8px;text-align:end"><a href="{{ route('account.deletion.show', $rtl ? [] : ['lang' => 'ar']) }}" lang="{{ $rtl ? 'en' : 'ar' }}" hreflang="{{ $rtl ? 'en' : 'ar' }}">{{ $t('switch') }}</a></p>
                <h1 class="tkt-h2">{{ $t('title') }}</h1>
                <p>{{ $t('intro') }}</p>
            </div>

            {{-- session('status') is shown by the site layout. --}}
            @if($errors->any())
                <div class="tkt-alert tkt-alert--danger" role="alert" style="margin-bottom:16px">{{ $errors->first() }}</div>
            @endif

            @if($step === 'done')
                <div class="tkt-alert tkt-alert--success" role="status" data-deletion-done>
                    <div>
                        @if(!empty($existing))
                            <p style="margin:0" data-deletion-existing="{{ $existing['state'] }}">{{ $t('existing_'.$existing['state'], ['date' => $existing['date']]) }}</p>
                        @else
                            <p style="margin:0">{{ $t('done') }}</p>
                        @endif
                        @if($reference)<p style="margin:6px 0 0"><strong>{{ $t('done_reference', ['reference' => $reference]) }}</strong></p>@endif
                    </div>
                </div>
            @elseif($step === 'code')
                <p>{{ $t('code_intro', ['email' => $email]) }}</p>
                <form method="POST" action="{{ route('account.deletion.confirm') }}" data-tkt-submit>
                    @csrf {!! $langField !!}
                    <div class="tkt-field">
                        <label class="tkt-label" for="code">{{ $t('code') }}</label>
                        <input class="tkt-input" id="code" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required autofocus dir="ltr">
                    </div>
                    <div class="tkt-field">
                        <label class="tkt-check"><input type="checkbox" name="confirm" value="1" required><span>{{ $t('confirm') }}</span></label>
                    </div>
                    <button class="tkt-btn tkt-btn--primary tkt-btn--lg tkt-btn--block" type="submit">{{ $t('submit') }}</button>
                </form>
                <form method="POST" action="{{ route('account.deletion.restart') }}" style="margin-top:12px">
                    @csrf {!! $langField !!}
                    <button class="tkt-btn tkt-btn--block" type="submit">{{ $t('other_email') }}</button>
                </form>
            @else
                <ol style="list-style:decimal;padding-inline-start:20px;margin:0 0 16px">
                    @foreach($t('steps') as $line)<li>{{ $line }}</li>@endforeach
                </ol>
                <form method="POST" action="{{ route('account.deletion.send') }}" data-tkt-submit>
                    @csrf {!! $langField !!}
                    <div class="tkt-field">
                        <label class="tkt-label" for="email">{{ $t('email') }}</label>
                        <input class="tkt-input" id="email" type="email" name="email" value="{{ old('email', $email) }}" autocomplete="email" required autofocus dir="ltr">
                    </div>
                    <div class="tkt-field">
                        <label class="tkt-label" for="reason">{{ $t('reason') }}</label>
                        <textarea class="tkt-textarea" id="reason" name="reason" maxlength="500">{{ old('reason') }}</textarea>
                    </div>
                    <button class="tkt-btn tkt-btn--primary tkt-btn--lg tkt-btn--block" type="submit">{{ $t('send') }}</button>
                </form>
            @endif

            <div class="tkt-prose" style="margin-top:24px">
                <h2 class="tkt-h4">{{ $t('h_process') }}</h2>
                <ul>@foreach($t('process') as $line)<li>{{ $line }}</li>@endforeach</ul>
                @if($timeframeDays)<p>{{ $t('timeframe', ['days' => (int) $timeframeDays]) }}</p>@endif

                <h2 class="tkt-h4">{{ $t('h_tickets') }}</h2>
                <p>{{ $t('tickets') }}</p>

                <h2 class="tkt-h4">{{ $t('h_deleted') }}</h2>
                <ul>@foreach($t('deleted') as $line)<li>{{ $line }}</li>@endforeach</ul>

                <h2 class="tkt-h4">{{ $t('h_kept') }}</h2>
                <ul>@foreach($t('kept') as $line)<li>{{ $line }}</li>@endforeach</ul>

                <p>{!! $t('help', ['contact' => e(url('/contact')), 'privacy' => e(url('/privacy-policy'))]) !!}</p>
            </div>
        </div>
    </div>
</section>
@endsection
