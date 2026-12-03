@extends('site.layout')
@section('languagePickerInHeader', '1')
@section('documentLanguage', 'en')
@section('fullTitle', 'Nearby Teacher by BSL')
@section('description', 'Find teachers and institutes near you with Nearby Teacher by BSL.')
@section('meta')
    <link rel="canonical" href="{{ \App\Services\SeoDirectory::url('/') }}">
    <meta name="application-name" content="Nearby Teacher by BSL">
    <meta property="og:site_name" content="Nearby Teacher by BSL">
    <meta property="og:title" content="Nearby Teacher by BSL">
    <meta property="og:url" content="{{ \App\Services\SeoDirectory::url('/') }}">
    <script type="application/ld+json">{!! json_encode([
        '@context' => 'https://schema.org',
        '@type' => 'WebSite',
        'name' => 'Nearby Teacher by BSL',
        'alternateName' => 'Nearby Teacher',
        'url' => \App\Services\SeoDirectory::url('/'),
    ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) !!}</script>
@endsection
@section('content')
<main class="wrap">
    <h1>Nearby Teacher by BSL</h1>
    <p class="sub">Find teachers and institutes near you.</p>
    <a class="btn" href="{{ \App\Services\SeoDirectory::url('/directory') }}">Browse teachers and institutes</a>
</main>
@endsection
