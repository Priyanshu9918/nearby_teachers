@extends('emails.nearby_teacher.layout')

@section('content')
    <p>Hi {{ $name }},</p>
    <p>Students near you are looking for a {{ $subject }} teacher.</p>
    <p>British School of Language has launched Nearby Teacher, an app where students and parents find teachers near them in 30 seconds.</p>
    <p>As a teacher, you can create a free profile and get:</p>
    <ul style="padding-left:22px;line-height:1.7;">
        <li>Your own public web page that students can also find on Google.</li>
        <li>Enquiries from students within 1, 2, 3, 5, 7 or 14 km, sent straight to you.</li>
        <li>Higher ranking in search as you earn referral points by sharing your profile.</li>
    </ul>
    <p>You teach, you set your own fees, and students contact you directly.</p>
    @include('emails.nearby_teacher.partials.app-links', ['prompt' => 'Create your free profile:'])
@endsection

@section('unsubscribe')
    <p style="margin:24px 0 0;color:#6f6861;font-size:12px;">
        Don't want these emails? <a href="{{ $unsubscribe_link }}" style="color:#176b53;">Unsubscribe</a>.
    </p>
@endsection
