@if (isset($prompt) && $prompt !== '')
    <p style="margin:20px 0 6px;font-weight:bold;">{{ $prompt }}</p>
@endif
<p style="margin:0;line-height:1.9;">
    <a href="{{ $android_url }}" style="color:#176b53;">Android</a><br>
    <a href="{{ $iphone_url }}" style="color:#176b53;">iPhone</a>
</p>
