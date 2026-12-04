@extends('emails.nearby_teacher.layout')

@section('content')
    <p>Hi {{ $name }},</p>
    <p><strong>{{ $institute_name }}</strong> is now live on Nearby Teacher. Students near you can find your institute and contact you directly.</p>
    <p>Your institute's web page:<br>
        <a href="{{ $profile_link }}" style="color:#176b53;">{{ $profile_link }}</a>
    </p>
    <p>To appear higher in search results, share your page with students, parents and staff. Every app download from your shared link earns you referral points, and more points place you higher.</p>
    @include('emails.nearby_teacher.partials.app-links', ['prompt' => 'Add all the subjects and courses you teach so you appear in every matching search:'])
@endsection
