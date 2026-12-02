<?php

namespace Tests\Unit;

use App\Services\SeoInrEstimate;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SeoInrEstimateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
    }

    public function test_converts_saved_foreign_prices_using_one_cached_reference_response(): void
    {
        Http::fake(['api.frankfurter.dev/*' => Http::response([
            ['base' => 'INR', 'quote' => 'USD', 'rate' => 0.01],
            ['base' => 'INR', 'quote' => 'EUR', 'rate' => 0.009],
        ])]);

        $estimate = app(SeoInrEstimate::class);
        $this->assertSame(500.0, $estimate->convert(5, 'usd'));
        $this->assertEqualsWithDelta(555.56, $estimate->convert(5, 'EUR'), 0.01);
        $this->assertNull($estimate->convert(5, 'INR'));
        $this->assertNull($estimate->convert(5, 'XYZ'));
        Http::assertSentCount(1);
    }

    public function test_unavailable_rates_leave_original_price_without_inventing_conversion(): void
    {
        Http::fake(['api.frankfurter.dev/*' => Http::response([], 503)]);

        $estimate = app(SeoInrEstimate::class);
        $this->assertNull($estimate->convert(5, 'GBP'));
        $this->assertNull($estimate->convert(5, 'GBP'));
        Http::assertSentCount(1);
    }
}
