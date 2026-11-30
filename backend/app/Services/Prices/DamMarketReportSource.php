<?php

namespace App\Services\Prices;

use Carbon\CarbonInterface;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * DAM's public per-market daily report: https://market.dam.gov.bd/market_daily_price_report
 *
 * There is no API. The page is a PHP form: GET it for a session cookie and a CSRF token
 * (csrf_webspice_tkn), then POST division / district / upazila / market / price types / date
 * and read the HTML table back. Rendering takes ~35-45 s per market, so the timeout is long
 * and the whole run has a time budget. Checked on 30 Nov 2026: the form works but returned an
 * empty table for every market and date tried, i.e. markets are not filing reports there.
 * Empty tables are a valid "nothing reported" answer, not an error.
 */
class DamMarketReportSource implements PriceSource
{
    public function __construct(private DamReportParser $parser) {}

    public function name(): string
    {
        return 'dam_market_report';
    }

    public function fetch(CarbonInterface $date): iterable
    {
        $config = config('agri.prices.dam');
        $started = microtime(true);
        $cookies = new CookieJar;

        $page = DamHttp::client($cookies, 30)->get('/market_daily_price_report');
        $token = $page->successful() && preg_match('/name="csrf_webspice_tkn"\s+value="([^"]+)"/', $page->body(), $m) ? $m[1] : null;
        if (! $token) {
            throw new \RuntimeException('DAM report form gave no CSRF token (HTTP '.$page->status().').');
        }

        foreach ($config['markets'] as [$division, $district, $upazila, $market, $ourDistrict]) {
            if (microtime(true) - $started > $config['time_budget_s']) {
                Log::warning('prices.dam_market_report: time budget used up, stopping early');
                break;
            }
            try {
                $response = DamHttp::client($cookies)->asForm()->post('/market_daily_price_report', [
                    'csrf_webspice_tkn' => $token,
                    'Division_id' => [$division],
                    'District_id' => [$district],
                    'Subdistrict_id' => [$upazila],
                    'Market_id' => [$market],
                    'PriceType_id' => array_map('strval', array_keys($config['price_types'])),
                    'date' => $date->format('Y-m-d'),
                    'filter' => 'Generate Report',
                ]);
                if (! $response->successful()) {
                    Log::warning('prices.dam_market_report: market request failed', ['market' => $market, 'status' => $response->status()]);

                    continue;
                }
                foreach ($this->parser->parse($response->body()) as $row) {
                    yield $row + [
                        'commodity' => $row['variety'],
                        'district' => $ourDistrict,
                        'market' => trim(explode('|', $market, 2)[1] ?? $market),
                        'price_date' => $date->toDateString(),
                    ];
                }
            } catch (ConnectionException $e) {
                Log::warning('prices.dam_market_report: market timed out', ['market' => $market, 'error' => $e->getMessage()]);
            } catch (Throwable $e) {
                Log::error('prices.dam_market_report: market failed', ['market' => $market, 'error' => $e->getMessage()]);
            }
        }
    }
}
