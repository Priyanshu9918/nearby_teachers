@php
    $androidUrl = config('services.nearby_teacher.android_play_store_url');
    $iosUrl = config('services.nearby_teacher.ios_app_store_url');
@endphp
<div class="directory-actions directory-store-actions">
    @if (filled($androidUrl))<a class="directory-contact" href="{{ $androidUrl }}">Download for Android</a>@endif
    @if (filled($iosUrl))<a class="directory-contact" href="{{ $iosUrl }}">Download for iOS</a>@endif
    <a class="directory-profile" href="{{ $profileUrl }}">{{ $labels['profile'] }}</a>
</div>
