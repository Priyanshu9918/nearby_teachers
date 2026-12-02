<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

final class SeoInrEstimate
{
    /** @return array{amount: float, currency: string, inr: ?float, approximate: bool} */
    public function display(float $amount, ?string $savedCurrency, ?string $country): array
    {
        $savedCurrency = strtoupper(trim((string) $savedCurrency));
        $countryCurrency = CountryCurrency::forCountry($country);
        $fallback = ['amount' => $amount, 'currency' => $savedCurrency, 'inr' => null, 'approximate' => false];
        if ($amount < 0 || ! preg_match('/^[A-Z]{3}$/D', $savedCurrency) || $countryCurrency === null) {
            return $fallback;
        }
        if ($savedCurrency === 'INR' && $countryCurrency === 'INR') {
            return $fallback;
        }

        $rates = $this->rates();
        $savedRate = $savedCurrency === 'INR' ? 1.0 : ($rates[$savedCurrency] ?? null);
        $countryRate = $countryCurrency === 'INR' ? 1.0 : ($rates[$countryCurrency] ?? null);
        if (! is_numeric($savedRate) || (float) $savedRate <= 0
            || ! is_numeric($countryRate) || (float) $countryRate <= 0) {
            return $fallback;
        }

        $inr = $amount / (float) $savedRate;

        return ['amount' => $inr * (float) $countryRate, 'currency' => $countryCurrency,
            'inr' => $countryCurrency === 'INR' ? null : $inr,
            'approximate' => $savedCurrency !== $countryCurrency];
    }

    /** Return an indicative INR value without changing the profile's saved price. */
    public function convert(float $amount, ?string $currency): ?float
    {
        $currency = strtoupper(trim((string) $currency));
        if ($amount < 0 || ! preg_match('/^[A-Z]{3}$/D', $currency)) {
            return null;
        }
        if ($currency === 'INR') {
            return null;
        }

        $rates = $this->rates();
        $inrToCurrency = $rates[$currency] ?? null;

        return is_numeric($inrToCurrency) && (float) $inrToCurrency > 0
            ? $amount / (float) $inrToCurrency : null;
    }

    private function rates(): array
    {
        $rates = Cache::get('seo.inr_reference_rates.v1');
        if (! is_array($rates)) {
            try {
                $response = Http::acceptJson()->timeout(3)
                    ->get('https://api.frankfurter.dev/v2/rates', ['base' => 'INR']);
                $rows = $response->successful() ? $response->json() : null;
                $rates = [];
                if (is_array($rows)) {
                    foreach ($rows as $row) {
                        if (is_array($row) && is_string($row['quote'] ?? null)
                            && is_numeric($row['rate'] ?? null) && (float) $row['rate'] > 0) {
                            $rates[strtoupper($row['quote'])] = (float) $row['rate'];
                        }
                    }
                }
                Cache::put('seo.inr_reference_rates.v1', $rates, $rates === [] ? now()->addMinutes(5) : now()->addDay());
            } catch (Throwable) {
                Cache::put('seo.inr_reference_rates.v1', [], now()->addMinutes(5));
                return [];
            }
        }

        return $rates;
    }
}
