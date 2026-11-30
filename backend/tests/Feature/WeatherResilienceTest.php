<?php

namespace Tests\Feature;

use App\Models\CropCycle;
use App\Models\Field;
use App\Models\User;
use App\Services\Agronomy;
use App\Services\NasaPowerClient;
use App\Services\WeatherSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class WeatherResilienceTest extends TestCase
{
    use RefreshDatabase;

    private const ATLAS = '*/v1/weather/forecast*';

    private const OPEN_METEO = 'api.open-meteo.com/*';

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
    }

    private function field(float $lat = 24.75, float $lng = 90.42): Field
    {
        $farmer = User::create(['name' => 'Karim', 'phone' => '0171'.random_int(1000000, 9999999), 'password' => 'password', 'role' => 'farmer', 'district' => 'Mymensingh']);

        return Field::create(['farmer_id' => $farmer->id, 'created_by' => $farmer->id, 'name' => 'North', 'lat' => $lat, 'lng' => $lng, 'area_acres' => 1, 'district' => 'Mymensingh',
            'boundary' => ['type' => 'Polygon', 'coordinates' => [[[$lng, $lat], [$lng + 0.001, $lat], [$lng + 0.001, $lat + 0.001], [$lng, $lat]]]]]);
    }

    private function openMeteoBody(): array
    {
        $days = 7;

        return [
            'current' => ['temperature_2m' => 28.4, 'relative_humidity_2m' => 82, 'precipitation_probability' => 70, 'weather_code' => 61, 'wind_speed_10m' => 9],
            'daily' => [
                'time' => array_map(fn ($i) => today()->addDays($i)->toDateString(), range(0, $days - 1)),
                'weather_code' => array_fill(0, $days, 63),
                'temperature_2m_max' => array_fill(0, $days, 31),
                'relative_humidity_2m_mean' => array_fill(0, $days, 90),
                'precipitation_probability_max' => array_fill(0, $days, 85),
                'wind_speed_10m_max' => array_fill(0, $days, 12),
            ],
        ];
    }

    public function test_open_meteo_takes_over_when_atlas_fails(): void
    {
        Http::fake([self::ATLAS => Http::response('down', 500), self::OPEN_METEO => Http::response($this->openMeteoBody())]);
        $field = $this->field();

        app(WeatherSync::class)->sync($field);

        $weather = $field->fresh()->weather;
        $this->assertSame('open_meteo', $weather['source']);
        $this->assertFalse($weather['cached']);
        $this->assertSame(today()->format('l'), $weather['daily'][0]['day']);
        $this->assertSame(28.4, $weather['current']['temp_c']);
        $this->assertNotNull($field->fresh()->weather_risk);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'open-meteo') && $r['timezone'] === 'Asia/Dhaka');
    }

    public function test_atlas_answers_are_labelled_with_their_source(): void
    {
        Http::fake([self::ATLAS => Http::response(['data' => ['place' => 'Mymensingh', 'current' => ['condition' => 'Sunny', 'temperatureC' => 30],
            'daily' => [['day' => 'Friday', 'condition' => 'Sunny', 'highC' => 31, 'precipitationChance' => 10]]]])]);
        $field = $this->field();

        app(WeatherSync::class)->sync($field);

        $this->assertSame('atlas', $field->fresh()->weather['source']);
        $this->assertFalse($field->fresh()->weather['cached']);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'open-meteo'));
    }

    public function test_last_snapshot_is_kept_and_marked_cached_when_every_source_fails(): void
    {
        Http::fake([self::ATLAS => Http::response('down', 503), self::OPEN_METEO => Http::response('down', 503)]);
        $field = $this->field();
        $field->forceFill(['weather' => ['source' => 'atlas', 'cached' => false, 'daily' => [['day' => 'Friday']]], 'weather_risk' => 'low'])->save();

        app(WeatherSync::class)->sync($field);

        $fresh = $field->fresh();
        $this->assertTrue($fresh->weather['cached']);
        $this->assertSame('atlas', $fresh->weather['source']);
        $this->assertSame('Friday', $fresh->weather['daily'][0]['day']);
        $this->assertSame('low', $fresh->weather_risk);
    }

    public function test_circuit_breaker_stops_calling_atlas_after_repeated_failures(): void
    {
        Http::fake([self::ATLAS => Http::response('down', 500), self::OPEN_METEO => Http::response($this->openMeteoBody())]);
        $sync = app(WeatherSync::class);

        // Different points so the Open-Meteo cache does not hide a call.
        foreach ([24.70, 24.80, 24.90, 25.00, 25.10] as $lat) {
            $sync->fetch($lat, 90.42);
        }

        $atlasCalls = collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), '/v1/weather/forecast'))->count();
        $this->assertSame((int) config('services.weather_breaker.failures'), $atlasCalls);
        $this->assertTrue(Cache::has('breaker:atlas:open'));
    }

    public function test_sync_all_reports_counts_and_honours_the_time_budget(): void
    {
        Http::fake([self::ATLAS => Http::response('down', 500), self::OPEN_METEO => Http::response($this->openMeteoBody())]);
        $this->field(24.70);
        $this->field(24.80);

        $this->assertSame(['synced' => 2, 'failed' => 0, 'skipped' => 0], app(WeatherSync::class)->syncAll(600));
        $this->assertSame(['synced' => 0, 'failed' => 0, 'skipped' => 2], app(WeatherSync::class)->syncAll(-1));
        $this->artisan('agrinest:sync-weather')->assertSuccessful();
    }

    public function test_nasa_power_parses_daily_agro_data_and_treats_minus_999_as_missing(): void
    {
        $days = [];
        foreach (range(1, 40) as $i) {
            $days[today()->subDays(43 - $i)->format('Ymd')] = $i;
        }
        $tmax = array_map(fn ($i) => $i <= 20 ? 36.0 : 30.0, $days);
        $rain = array_map(fn () => 2.5, $days);
        $rain[array_key_first($days)] = -999;
        Http::fake(['power.larc.nasa.gov/*' => Http::response(['properties' => ['parameter' => [
            'T2M_MAX' => $tmax, 'T2M_MIN' => array_map(fn () => 22.0, $days), 'PRECTOTCORR' => $rain, 'ALLSKY_SFC_SW_DWN' => array_map(fn () => 18.0, $days),
        ]]])]);
        $client = app(NasaPowerClient::class);

        $data = $client->daily(24.75, 90.42);

        $this->assertSame('nasa_power', $data['source']);
        $this->assertFalse($data['cached']);
        $this->assertCount(40, $data['days']);
        $this->assertNull($data['days'][array_key_first($days)]['rain_mm']);
        Http::assertSent(fn ($r) => $r['community'] === 'AG' && str_contains($r['parameters'], 'T2M_MAX'));

        $this->assertTrue($client->daily(24.75, 90.42)['cached'], 'second call is served from cache');
        Http::assertSentCount(1);
        // Half the days at 36 °C → 5% off.
        $this->assertSame(0.95, $client->yieldFactor(24.75, 90.42));
        $this->assertSame(1.0, $client->yieldFactor(22.0, 89.0), 'no data → no adjustment');
    }

    public function test_yield_only_uses_nasa_power_when_the_flag_is_on(): void
    {
        $field = $this->field();
        $cycle = CropCycle::create(['field_id' => $field->id, 'crop' => 'rice', 'sown_on' => today()->subDays(30), 'expected_harvest_on' => today()->addDays(90), 'status' => 'active']);
        $hot = [];
        foreach (range(1, 40) as $i) {
            $hot[today()->subDays($i)->format('Ymd')] = ['t_max' => 36.0, 't_min' => 25.0, 'rain_mm' => 0.0, 'solar' => 20.0];
        }
        Cache::put('nasa-power:25.0:90.5', ['source' => 'nasa_power', 'days' => $hot], now()->addDay());

        config(['agri.yield.use_nasa_power' => false]);
        $default = app(Agronomy::class)->estimateYield($field, $cycle);
        config(['agri.yield.use_nasa_power' => true]);
        $adjusted = app(Agronomy::class)->estimateYield($field, $cycle);

        Http::assertNothingSent();
        $this->assertEqualsWithDelta($default['mid_kg'] * 0.92, $adjusted['mid_kg'], 1);
        $this->assertSame($default['potential_kg'], $adjusted['potential_kg']);
    }
}
