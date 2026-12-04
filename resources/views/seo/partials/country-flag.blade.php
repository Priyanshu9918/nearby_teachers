@php($flag = \App\Support\CountryFlag::emoji($countryCode))
@if ($flag)<span class="profile-country-flag" role="img" aria-label="{{ strtoupper($countryCode) }} flag">{{ $flag }}</span>@endif
