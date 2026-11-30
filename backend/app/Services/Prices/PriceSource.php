<?php

namespace App\Services\Prices;

use Carbon\CarbonInterface;

/**
 * A place prices come from. Sources only fetch and parse; PriceIngestor validates and stores.
 * Each yielded row is raw: commodity (any name), variety, district, market, unit, price_date,
 * and any of wholesale_min/max, retail_min/max as strings or numbers (Bangla digits allowed).
 */
interface PriceSource
{
    public function name(): string;

    /** @return iterable<array<string, mixed>> */
    public function fetch(CarbonInterface $date): iterable;
}
