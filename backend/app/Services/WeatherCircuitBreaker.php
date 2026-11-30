<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * A cache-backed circuit breaker for one upstream. After N failures in a row the circuit opens
 * and callers skip that upstream for the cooldown, so an hourly sync over thousands of fields
 * does not wait on a dead service for every field.
 */
class WeatherCircuitBreaker
{
    public function __construct(private string $name = 'atlas') {}

    public function isOpen(): bool
    {
        return Cache::has($this->key('open'));
    }

    public function success(): void
    {
        Cache::forget($this->key('failures'));
        Cache::forget($this->key('open'));
    }

    public function failure(): void
    {
        $cooldown = (int) config('services.weather_breaker.cooldown');
        $key = $this->key('failures');
        Cache::add($key, 0, $cooldown);
        $failures = Cache::increment($key);
        if ($failures >= (int) config('services.weather_breaker.failures')) {
            Cache::put($this->key('open'), true, $cooldown);
            Cache::forget($key);
            Log::warning("weather.breaker: {$this->name} circuit opened for {$cooldown}s");
        }
    }

    private function key(string $part): string
    {
        return "breaker:{$this->name}:$part";
    }
}
