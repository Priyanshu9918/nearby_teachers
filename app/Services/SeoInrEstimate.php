<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

final class SeoInrEstimate
{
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
                return null;
            }
        }

        $inrToCurrency = $rates[$currency] ?? null;

        return is_numeric($inrToCurrency) && (float) $inrToCurrency > 0
            ? $amount / (float) $inrToCurrency : null;
    }
}
