<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\MarketPrice;
use App\Models\User;
use App\Services\Prices\DamHttp;
use App\Services\Prices\PriceInsights;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PricesTest extends TestCase
{
    use RefreshDatabase;

    private function farmer(string $district = 'Mymensingh'): User
    {
        return User::create(['name' => 'Rahim', 'phone' => '01711'.random_int(100000, 999999), 'password' => 'password', 'role' => 'farmer', 'district' => $district]);
    }

    /** Ten days of onion prices ending today; the last day jumps 20% above the rest. */
    private function seedOnion(string $district, string $source = 'dam_market_report', bool $spike = true): void
    {
        foreach (range(9, 0) as $ago) {
            $price = ($spike && $ago === 0) ? 60 : 50;
            MarketPrice::create(['commodity' => 'onion', 'variety' => 'পেঁয়াজ', 'district' => $district, 'market' => 'Test', 'unit' => 'kg',
                'wholesale_min' => $price - 1, 'wholesale_max' => $price + 1, 'price_date' => today()->subDays($ago), 'source' => $source, 'fetched_at' => now()]);
        }
        // The app computed (and cached) reference prices at boot, before these rows existed;
        // the real ingest commands clear this cache the same way.
        cache()->forget('prices:reference:v1');
    }

    public function test_seed_csv_imports_and_is_labelled_as_seed_data(): void
    {
        $this->artisan('agrinest:prices:import', ['csv' => base_path('database/data/prices_seed.csv')])
            ->expectsOutputToContain('skipped 0')
            ->assertSuccessful();

        $this->assertSame(1800, MarketPrice::count());
        $this->assertSame(['seed_demo'], MarketPrice::distinct()->pluck('source')->all());
        $this->assertEqualsCanonicalizing(['rice', 'potato', 'onion', 'chilli', 'jute', 'lentil'], MarketPrice::distinct()->pluck('commodity')->all());
        $this->assertSame('maund', MarketPrice::where('commodity', 'jute')->value('unit'));
        $this->assertTrue(AuditLog::where('action', 'prices.imported')->exists());

        // Jute is quoted per maund (37.3 kg); the API speaks per kg.
        $jute = app(PriceInsights::class)->summary('jute', 'Rangpur');
        $this->assertSame('district', $jute['scope']);
        $this->assertEqualsWithDelta(80, $jute['latest']['price_per_kg'], 15);
        $this->assertTrue($jute['cached'], 'seed data is never presented as live');
    }

    public function test_import_rejects_files_without_the_needed_columns(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'prices');
        file_put_contents($path, "foo,bar\n1,2\n");
        $this->artisan('agrinest:prices:import', ['csv' => $path])->assertFailed();
        $this->artisan('agrinest:prices:import', ['csv' => '/nope.csv'])->assertFailed();
        unlink($path);
    }

    public function test_prices_endpoint_gives_latest_trend_and_an_explainable_sell_hint(): void
    {
        $this->seedOnion('Mymensingh');
        Sanctum::actingAs($this->farmer());

        $price = $this->getJson('/api/prices?commodity=onion')->assertOk()->json('price');

        $this->assertSame('district', $price['scope']);
        $this->assertSame('Mymensingh', $price['district']);
        $this->assertEquals(60, $price['latest']['price_per_kg']);
        $this->assertSame(today()->toDateString(), $price['latest']['date']);
        $this->assertEquals(20, $price['trend']['d7_pct']);
        $this->assertCount(10, $price['series']);
        $this->assertSame('sell', $price['hint']['action']);
        $this->assertStringContainsString('%', $price['hint']['bn']);
        $this->assertNotEmpty($price['disclaimer']['bn']);
        $this->assertFalse($price['cached']);
        $this->assertFalse($price['stale']);
        $this->assertSame('dam_market_report', $price['source']);
    }

    public function test_falls_back_to_national_then_to_the_reference_price(): void
    {
        $this->seedOnion('Dhaka', spike: false);
        Sanctum::actingAs($this->farmer('Bogura'));

        $onion = $this->getJson('/api/prices?commodity=onion')->assertOk()->json('price');
        $this->assertSame('national', $onion['scope']);
        $this->assertSame('hold', $onion['hint']['action']);

        $lentil = $this->getJson('/api/prices?commodity=lentil')->assertOk()->json('price');
        $this->assertSame('reference', $lentil['scope']);
        $this->assertEquals(config('agri.crops.lentil.price'), $lentil['latest']['price_per_kg']);
        $this->assertTrue($lentil['cached']);
        $this->assertSame('unknown', $lentil['hint']['action']);

        $all = $this->getJson('/api/prices')->assertOk()->json();
        $this->assertCount(count(config('agri.prices.aliases')), $all['prices']);
        $this->assertArrayNotHasKey('series', $all['prices'][0]);

        $this->getJson('/api/prices?commodity=gold')->assertUnprocessable();
    }

    public function test_old_data_is_flagged_stale(): void
    {
        MarketPrice::create(['commodity' => 'potato', 'district' => 'Dhaka', 'unit' => 'kg', 'retail_min' => 30, 'retail_max' => 34,
            'price_date' => today()->subDays(10), 'source' => 'dam_ticker', 'fetched_at' => now()->subDays(10)]);
        Sanctum::actingAs($this->farmer('Dhaka'));

        $price = $this->getJson('/api/prices?commodity=potato')->assertOk()->json('price');
        $this->assertTrue($price['stale']);
        $this->assertTrue($price['cached']);
        $this->assertSame('retail', $price['latest']['kind']);
    }

    public function test_fetch_stores_ticker_prices_and_survives_a_dead_source(): void
    {
        Sleep::fake();
        Http::fake([
            'market.dam.gov.bd/market_daily_price_report*' => fn () => throw new ConnectionException('timed out'),
            'market.dam.gov.bd/*' => Http::response('<span class="stockbox"><a href="#">পেঁয়াজ - দেশী</a>:&nbsp;৬০.০০ - ৬৪.০০</span>'
                .'<span class="stockbox"><a href="#">চিনি</a>:&nbsp;১২০ - ১২৫</span>'),
        ]);

        $this->artisan('agrinest:prices:fetch')->assertSuccessful();

        $row = MarketPrice::sole();
        $this->assertSame(['onion', 'Dhaka', 'dam_ticker'], [$row->commodity, $row->district, $row->source]);
        $this->assertEquals(62, ($row->retail_min + $row->retail_max) / 2);
        $audit = AuditLog::where('action', 'prices.fetched')->sole();
        $this->assertArrayHasKey('error', $audit->changes['sources']['dam_market_report']);
        $this->assertSame(1, $audit->changes['sources']['dam_ticker']['stored']);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'market.dam.gov.bd'));
    }

    public function test_tls_verification_is_only_disabled_for_the_configured_dam_hosts(): void
    {
        $options = fn () => DamHttp::client()->getOptions();

        $this->assertFalse($options()['verify']);
        config(['agri.prices.dam.url' => 'https://example.org']);
        $this->assertTrue($options()['verify']);
    }

    public function test_live_wholesale_prices_replace_the_market_reference_price(): void
    {
        $this->seedOnion('Mymensingh');

        $this->assertSame(['onion' => 60.0], app(PriceInsights::class)->referencePrices());
        // Retail-only data (the ticker) never replaces the farm-gate reference.
        MarketPrice::query()->delete();
        cache()->forget('prices:reference:v1');
        MarketPrice::create(['commodity' => 'rice', 'district' => 'Dhaka', 'unit' => 'kg', 'retail_min' => 60, 'retail_max' => 64, 'price_date' => today(), 'source' => 'dam_ticker', 'fetched_at' => now()]);
        $this->assertSame([], app(PriceInsights::class)->referencePrices());
    }
}
