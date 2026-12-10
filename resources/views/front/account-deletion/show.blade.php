@extends('front.layout.app')

@section('title', 'Delete your TKT House account')

@section('content')
<section class="tkt-container tkt-auth-page">
    <div class="tkt-auth-card">
        <div class="tkt-auth-card__body">
            <div class="tkt-auth__heading">
                <h1 class="tkt-h2">Delete your TKT House account</h1>
                <p>For the TKT House website and the TKT House app (Android and iPhone), by TKT House. You don't need the app to use this page.</p>
            </div>

            {{-- session('status') is shown by the site layout. --}}
            @if($errors->any())
                <div class="tkt-alert tkt-alert--danger" role="alert" style="margin-bottom:16px">{{ $errors->first() }}</div>
            @endif

            @if($step === 'done')
                <div class="tkt-alert tkt-alert--success" role="status" data-deletion-done>
                    Your request was received. We'll email you once your account has been deleted. Any app on your devices has been signed out.
                </div>
            @elseif($step === 'code')
                <p>Enter the 6-digit code we sent to <strong>{{ $email }}</strong>.</p>
                <form method="POST" action="{{ route('account.deletion.confirm') }}" data-tkt-submit>
                    @csrf
                    <div class="tkt-field">
                        <label class="tkt-label" for="code">Code</label>
                        <input class="tkt-input" id="code" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required autofocus>
                    </div>
                    <div class="tkt-field">
                        <label class="tkt-check"><input type="checkbox" name="confirm" value="1" required><span>I understand that my account will be deleted and I won't be able to sign in or see my tickets in the app.</span></label>
                    </div>
                    <button class="tkt-btn tkt-btn--primary tkt-btn--lg tkt-btn--block" type="submit">Delete my account</button>
                </form>
                <form method="POST" action="{{ route('account.deletion.restart') }}" style="margin-top:12px">
                    @csrf
                    <button class="tkt-btn tkt-btn--block" type="submit">Use a different email</button>
                </form>
            @else
                <ol style="list-style:decimal;padding-inline-start:20px;margin:0 0 16px">
                    <li>Enter the email address of your TKT House account.</li>
                    <li>We'll email you a 6-digit code to confirm it's you.</li>
                    <li>Enter the code to send your deletion request.</li>
                </ol>
                <form method="POST" action="{{ route('account.deletion.send') }}" data-tkt-submit>
                    @csrf
                    <div class="tkt-field">
                        <label class="tkt-label" for="email">Account email</label>
                        <input class="tkt-input" id="email" type="email" name="email" value="{{ old('email', $email) }}" autocomplete="email" required autofocus>
                    </div>
                    <div class="tkt-field">
                        <label class="tkt-label" for="reason">Reason (optional)</label>
                        <textarea class="tkt-textarea" id="reason" name="reason" maxlength="500">{{ old('reason') }}</textarea>
                    </div>
                    <button class="tkt-btn tkt-btn--primary tkt-btn--lg tkt-btn--block" type="submit">Send code</button>
                </form>
            @endif

            <div class="tkt-prose" style="margin-top:24px">
                <h2 class="tkt-h4">What is deleted</h2>
                <ul>
                    <li>Your account and sign-in details (name, email, phone, password).</li>
                    <li>Your app sign-ins, devices and notification settings.</li>
                    <li>Personal details on your orders and tickets, which are anonymised.</li>
                </ul>
                <h2 class="tkt-h4">What we keep, and why</h2>
                <ul>
                    <li>Order, payment, refund and invoice records, for as long as tax and accounting law requires. They are kept without your contact details where the law allows.</li>
                    <li>Records needed to prevent fraud or settle a dispute, until it is resolved.</li>
                </ul>
                <p>Tickets for upcoming events stop working once your account is deleted. Need help? <a href="{{ url('/contact') }}">Contact us</a>. See our <a href="{{ url('/privacy-policy') }}">privacy policy</a>.</p>
                <div dir="rtl" lang="ar" style="margin-top:16px">
                    <h2 class="tkt-h4">حذف حسابك في TKT House</h2>
                    <p>أدخل بريد حسابك، وسنرسل لك رمزًا من 6 أرقام لتأكيد أنك صاحب الحساب، ثم أدخل الرمز لإرسال طلب الحذف. نحذف بيانات حسابك ونُخفي بياناتك الشخصية في الطلبات والتذاكر، ونحتفظ بسجلات الطلبات والمدفوعات والفواتير للمدة التي يفرضها القانون فقط.</p>
                </div>
            </div>
        </div>
    </div>
</section>
@endsection
