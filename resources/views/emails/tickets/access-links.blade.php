@extends('emails.layouts.base', ['title' => 'Your TKT House ticket download links', 'heroTitle' => 'Your ticket links'])

@section('content')
<p>Someone asked for download links for the TKT House tickets linked to this e-mail address. Here they are:</p>
<ul>
    @foreach($links as $link)
        <li style="margin-bottom:8px"><strong>{{ $link['name'] }}</strong> ({{ $link['number'] }})<br><a href="{{ $link['url'] }}" rel="noreferrer">Download ticket PDF</a></li>
    @endforeach
</ul>
<p>Each link opens one ticket, expires in 3 days and works a limited number of times. You can also sign in to your account to see your tickets at any time.</p>
<p>If you didn't ask for this, you can ignore this e-mail; nobody else received these links.</p>
<p dir="rtl" style="margin-top:20px">طلب أحدهم روابط تنزيل تذاكر TKT House المرتبطة بهذا البريد. كل رابط يفتح تذكرة واحدة وتنتهي صلاحيته بعد 3 أيام. إذا لم تطلب ذلك يمكنك تجاهل هذه الرسالة.</p>
@endsection
