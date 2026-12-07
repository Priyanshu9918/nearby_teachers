@php
    $headerCountry = $headerCountry ?? null;
    $headerLanguage = $language ?? 'en';
    $headerCopy = ['cities' => $labels['cities'], 'become' => $labels['become'], 'get_app' => $labels['get_app']];
    $headerDownload = isset($providerSlug)
        ? route('download', ['type' => $providerType ?? 'teacher', 'slug' => $providerSlug])
        : route('download');
@endphp
<header class="teacher-topbar directory-topbar">
    <div>
        <a class="teacher-brand" href="{{ isset($providerType) ? \App\Services\SeoDirectory::url('/') : \App\Services\SeoDirectory::url('/directory') }}">
            Nearby Teacher <small>by BSL</small>
        </a>
        <nav aria-label="Main navigation">
            @if (isset($providerType))<span style="font-size:12px;color:var(--app-primary);font-weight:650">{{ $labels[$providerType] }}</span>@endif
            <span style="font-size:12px;color:var(--app-primary);font-weight:650">{{ $labels['subjects'] ?? 'Subjects taught' }}</span>
            <span style="font-size:12px;color:var(--app-primary);font-weight:650">{{ $headerCopy['cities'] }}</span>
            @unless (isset($providerType))<a href="{{ route('download', ['type' => 'teacher']) }}">{{ $headerCopy['become'] }}</a>@endunless
        </nav>
        <a class="directory-app-link" href="{{ $headerDownload }}">{{ $headerCopy['get_app'] }}</a>
    </div>
</header>
