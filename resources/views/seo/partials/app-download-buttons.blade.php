@php
    $androidUrl = config('services.nearby_teacher.android_play_store_url');
    $iosUrl = config('services.nearby_teacher.ios_app_store_url');
@endphp
@if (filled($androidUrl) || filled($iosUrl))
    <div class="teacher-store-links">
        @if (filled($androidUrl))<a class="btn" href="{{ $androidUrl }}">Download for Android</a>@endif
        @if (filled($iosUrl))<a class="btn" href="{{ $iosUrl }}">Download for iOS</a>@endif
    </div>
@endif
