@php($price = app(\App\Services\SeoInrEstimate::class)->display((float) $amount, $currency, $country))
@if ($price['approximate'])≈ @endif{{ number_format($price['amount'], 2) }} {{ $price['currency'] }}@if ($price['inr'] !== null) <span title="Approximate INR value using Frankfurter reference exchange rates">(≈ ₹{{ number_format($price['inr'], $price['inr'] < 1 ? 2 : 0) }})</span>@endif
