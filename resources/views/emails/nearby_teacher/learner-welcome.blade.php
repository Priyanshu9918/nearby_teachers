@extends('emails.nearby_teacher.layout')

@section('content')
    <p>Hi {{ $name }},</p>
    <p>Welcome to Nearby Teacher by British School of Language.</p>
    <p>Here's how to find the right teacher in 30 seconds:</p>
    <ul style="padding-left:22px;line-height:1.7;">
        <li>Choose what you want to learn: maths, English, music, coding, dance and 280+ more subjects, or add your own subject.</li>
        <li>Pick how far you can travel (1, 2, 3, 5, 7 or 14 km) or choose online classes.</li>
        <li>Contact the teacher directly: no middleman.</li>
    </ul>
    @include('emails.nearby_teacher.partials.app-links', ['prompt' => 'Find a teacher now:'])
@endsection
