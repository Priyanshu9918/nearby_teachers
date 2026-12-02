@php($inrEstimate = app(\App\Services\SeoInrEstimate::class)->convert((float) $amount, $currency))
@if ($inrEstimate !== null)<span class="inr-estimate" title="Approximate INR value using Frankfurter reference exchange rates">(≈ ₹{{ number_format($inrEstimate, 0) }})</span>@endif
