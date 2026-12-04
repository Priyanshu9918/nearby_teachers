@extends('emails.nearby_teacher.layout')

@section('content')
    <p>Hi {{ $name }},</p>
    <p>{{ $student_name }} has sent you an enquiry on Nearby Teacher.</p>
    <p><strong>Subject:</strong> {{ $subject }}<br>
        <strong>Area:</strong> {{ $area }}
    </p>
    <p>Students usually choose the first teacher who replies, so please answer soon:</p>
    @include('emails.nearby_teacher.partials.app-links', ['prompt' => 'Reply now:'])
@endsection
