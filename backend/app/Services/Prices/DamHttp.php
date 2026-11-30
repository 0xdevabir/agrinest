<?php

namespace App\Services\Prices;

use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * HTTP client for DAM's sites: long timeout, retries with exponential backoff on connection
 * failures, and TLS verification switched off ONLY for hosts in agri.prices.dam.insecure_hosts
 * (dam.gov.bd serves an incomplete certificate chain). Every other host is verified as usual.
 */
class DamHttp
{
    public static function client(?CookieJar $cookies = null, ?int $timeout = null): PendingRequest
    {
        $config = config('agri.prices.dam');
        $host = (string) parse_url($config['url'], PHP_URL_HOST);
        $options = ['verify' => ! in_array($host, $config['insecure_hosts'], true)];
        if ($cookies) {
            $options['cookies'] = $cookies;
        }

        return Http::baseUrl($config['url'])
            ->withOptions($options)
            ->withUserAgent('AgriNest-PriceBot/1.0')
            ->connectTimeout(15)
            ->timeout($timeout ?? $config['timeout'])
            ->retry(
                $config['retries'] + 1,
                fn (int $attempt) => 2000 * 2 ** ($attempt - 1),
                fn ($e) => $e instanceof ConnectionException,
                throw: false,
            );
    }
}
