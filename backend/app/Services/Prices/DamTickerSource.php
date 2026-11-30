<?php

namespace App\Services\Prices;

use Carbon\CarbonInterface;

/**
 * The price ticker on https://market.dam.gov.bd/ (the scrolling "stockbox" marquee).
 *
 * It is the one DAM price feed that answered reliably on 30 Nov 2026: a fast GET with today's
 * Dhaka retail range (Tk/kg) for ~22 staples, including rice (Aman/Boro: coarse/medium/fine),
 * onion and green chilli. It has no date, so rows are stamped with the fetch date, and no
 * market, so they are stored as district "Dhaka", market "DAM Dhaka retail".
 *
 *   <span class="stockbox"><a href="#পেঁয়াজ - দেশী">পেঁয়াজ - দেশী</a>:&nbsp;৬০.০০ - ৬৪.০০ <span …>▲০.০০%</span></span>
 */
class DamTickerSource implements PriceSource
{
    public function name(): string
    {
        return 'dam_ticker';
    }

    public function fetch(CarbonInterface $date): iterable
    {
        $response = DamHttp::client(null, 30)->get('/');
        if (! $response->successful()) {
            throw new \RuntimeException('DAM ticker page returned HTTP '.$response->status().'.');
        }

        return $this->parse($response->body(), $date);
    }

    /** @return list<array<string, mixed>> */
    public function parse(string $html, CarbonInterface $date): array
    {
        preg_match_all('/class="stockbox"[^>]*>\s*<a[^>]*>([^<]+)<\/a>\s*:?\s*(?:&nbsp;|\s)*([০-৯0-9.,]+)\s*-\s*([০-৯0-9.,]+)/u', $html, $matches, PREG_SET_ORDER);
        $rows = [];
        foreach ($matches as [, $name, $min, $max]) {
            $rows[] = [
                'commodity' => trim(html_entity_decode($name)),
                'variety' => trim(html_entity_decode($name)),
                'district' => 'Dhaka',
                'market' => 'DAM Dhaka retail',
                'unit' => 'kg',
                'retail_min' => $min,
                'retail_max' => $max,
                'price_date' => $date->toDateString(),
            ];
        }

        return $rows;
    }
}
