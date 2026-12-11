@extends('front.layout.app')

@section('title', 'Get your ticket')
@section('no_tracking', '1')

@push('styles')<meta name="referrer" content="no-referrer"><meta name="robots" content="noindex, nofollow">@endpush

@section('content')
<section class="tkt-container tkt-auth-page">
    <div class="tkt-auth-card">
        <div class="tkt-auth-card__body" data-ticket-access="{{ $state }}">
            <div class="tkt-auth__heading">
                <h1 class="tkt-h2">Get your ticket</h1>
                @if($state === 'invalid')
                    <p>This download link has expired, was used too many times, or the ticket is no longer valid.</p>
                @elseif($state === 'paused')
                    <p>Ticket downloads by link are temporarily unavailable. Your ticket is still valid. Sign in to your account to download it, or contact support.</p>
                @elseif($state === 'legacy')
                    <p>For your security, ticket download links now expire and are sent only to the e-mail address on the booking.</p>
                @elseif($state === 'sent')
                    <p>If we found tickets for these details, we sent fresh download links to the e-mail address on the booking. Check your inbox (and spam folder) in a few minutes.</p>
                @else
                    <p>Enter the e-mail address used for the booking or for the ticket holder. We will e-mail fresh download links to that address.</p>
                @endif
            </div>

            @if($errors->any())
                <div class="tkt-alert tkt-alert--danger" role="alert" style="margin-bottom:16px">{{ $errors->first() }}</div>
            @endif

            @if($state === 'legacy' && $ticketNumber)
                <form method="POST" action="{{ route('front.tickets.access.ticket', ['ticketNumber' => $ticketNumber]) }}" data-tkt-submit style="margin-bottom:16px">
                    @csrf
                    <button class="tkt-btn tkt-btn--primary tkt-btn--lg tkt-btn--block" type="submit">E-mail me this ticket</button>
                </form>
            @endif

            @if($state !== 'sent')
                <form method="POST" action="{{ route('front.tickets.access.email') }}" data-tkt-submit>
                    @csrf
                    <div class="tkt-field">
                        <label class="tkt-label" for="email">E-mail address</label>
                        <input class="tkt-input" id="email" name="email" type="email" autocomplete="email" required dir="ltr" value="{{ old('email') }}">
                    </div>
                    <button class="tkt-btn tkt-btn--block" type="submit">E-mail me my tickets</button>
                </form>
            @endif

            <p style="margin-top:16px">Have an account? <a href="{{ route('front.account.tickets') }}">Sign in to see your tickets</a>.</p>
            <p dir="rtl" lang="ar" style="margin-top:16px">لأمانك، أصبحت روابط تنزيل التذاكر مؤقتة وتُرسل فقط إلى البريد المسجّل في الحجز. أدخل بريدك وسنرسل روابط جديدة، أو سجّل الدخول إلى حسابك.</p>
        </div>
    </div>
</section>
@endsection
