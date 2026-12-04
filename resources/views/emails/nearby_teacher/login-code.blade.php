@extends('emails.nearby_teacher.layout')

@section('content')
    <p>Hi,</p>
    <p>Your Nearby Teacher login code is <strong>{{ $otp }}</strong>. It is valid for 10 minutes.</p>
    <p>If you did not ask for this code, you can ignore this email. Never share this code with anyone, including BSL staff.</p>
    @include('emails.nearby_teacher.partials.app-links', ['prompt' => 'Get the Nearby Teacher app:'])
@endsection
