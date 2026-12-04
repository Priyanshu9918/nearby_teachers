@extends('emails.nearby_teacher.layout')

@section('content')
    <p>Hi {{ $name }},</p>
    <p>Your Nearby Teacher profile is live. Students near you can now find you and contact you directly.</p>
    <p>Your own web page is ready too, so students can also find you on Google:<br>
        <a href="{{ $profile_link }}" style="color:#176b53;">{{ $profile_link }}</a>
    </p>
    <p><strong>How to appear higher in search results</strong><br>
        Share your profile. Every app download from your shared link earns you referral points, and teachers with more points are shown higher.
    </p>
    @include('emails.nearby_teacher.partials.app-links', ['prompt' => 'Complete your profile, add a clear photo, and share your page today:'])
@endsection
