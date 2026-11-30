<?php

namespace App\Console\Commands;

use App\Services\Audit;
use App\Services\Prices\PriceIngestor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Loads price history from a CSV.
 *
 * - Demo seed: php artisan agrinest:prices:import database/data/prices_seed.csv
 *   (rows carry source=seed_demo, so the API labels them as seed data, never as live).
 * - AgriPriceBD (https://data.mendeley.com/datasets/bkmxnrn3hn): Mendeley needs a manual
 *   download ("Download All", unzip), then import each CSV with --source=agripricebd and
 *   --district=<name> if the file has no district column.
 *
 * Headers are matched loosely (English or Bangla); unknown columns are ignored and bad rows skipped.
 */
class ImportPrices extends Command
{
    protected $signature = 'agrinest:prices:import {csv : Path to a CSV file} {--source=csv_import : Source label when the file has no source column} {--district= : District when the file has no district column}';

    protected $description = 'Import historical market prices from a CSV';

    private const HEADERS = [
        'commodity' => ['commodity', 'product', 'item', 'crop', 'name', 'পণ্য', 'পন্যের নাম'],
        'variety' => ['variety', 'description', 'বিবরণ'],
        'price_date' => ['price_date', 'date', 'তারিখ'],
        'district' => ['district', 'location', 'জেলা'],
        'market' => ['market', 'বাজার'],
        'unit' => ['unit', 'একক', 'পরিমাপ'],
        'wholesale_min' => ['wholesale_min', 'wholesale', 'wholesale_price', 'পাইকারী'],
        'wholesale_max' => ['wholesale_max'],
        'retail_min' => ['retail_min', 'retail', 'retail_price', 'price', 'খুচরা'],
        'retail_max' => ['retail_max'],
        'source' => ['source'],
    ];

    public function handle(PriceIngestor $ingestor): int
    {
        $path = $this->argument('csv');
        $handle = is_readable($path) ? fopen($path, 'r') : false;
        if (! $handle) {
            $this->error("Cannot read $path");

            return self::FAILURE;
        }
        $header = fgetcsv($handle, escape: '\\');
        if (! $header) {
            $this->error('The CSV is empty.');

            return self::FAILURE;
        }
        $header = array_map(fn ($h) => mb_strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))), $header);
        $columns = [];
        foreach (self::HEADERS as $field => $names) {
            foreach ($names as $name) {
                if (($i = array_search($name, $header, true)) !== false) {
                    $columns[$field] = $i;
                    break;
                }
            }
        }
        if (! isset($columns['commodity'], $columns['price_date'])) {
            $this->error('Need at least a commodity and a date column. Found: '.implode(', ', $header));

            return self::FAILURE;
        }

        $totals = ['read' => 0, 'stored' => 0, 'skipped' => 0, 'reasons' => []];
        $buffer = [];
        $flush = function () use (&$buffer, &$totals, $ingestor) {
            foreach ($buffer as $source => $rows) {
                $counts = $ingestor->ingest($rows, $source);
                foreach (['read', 'stored', 'skipped'] as $k) {
                    $totals[$k] += $counts[$k];
                }
                foreach ($counts['reasons'] as $reason => $n) {
                    $totals['reasons'][$reason] = ($totals['reasons'][$reason] ?? 0) + $n;
                }
            }
            $buffer = [];
        };

        $n = 0;
        while (($line = fgetcsv($handle, escape: '\\')) !== false) {
            if ($line === [null]) {
                continue; // blank line
            }
            $row = [];
            foreach ($columns as $field => $i) {
                $row[$field] = $line[$i] ?? null;
            }
            $row['district'] = ($row['district'] ?? null) ?: $this->option('district');
            // A per-row source column (the seed file) wins, so seed data stays labelled as seed.
            $source = ($row['source'] ?? null) ?: $this->option('source');
            unset($row['source']);
            $buffer[$source][] = $row;
            if (++$n % 2000 === 0) {
                $flush();
            }
        }
        $flush();
        fclose($handle);

        Cache::forget('prices:reference:v1');
        app(Audit::class)->record('prices.imported', null, ['file' => basename($path)] + $totals, ['label' => 'prices']);

        $this->info(sprintf('Read %d, stored %d, skipped %d.', $totals['read'], $totals['stored'], $totals['skipped']));
        foreach ($totals['reasons'] as $reason => $count) {
            $this->line("  skipped ($reason): $count");
        }

        return self::SUCCESS;
    }
}
