<?php

namespace App\Console\Commands;

use App\Services\Audit;
use App\Services\Prices\PriceIngestor;
use App\Services\Prices\PriceSource;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Nightly DAM price fetch. Each source is isolated: a failure is logged and the run still exits 0,
 * so the scheduler never sees a crash and the API keeps serving the last stored prices as "cached".
 */
class FetchPrices extends Command
{
    protected $signature = 'agrinest:prices:fetch {--date= : Y-m-d, defaults to today} {--source=* : Only run these sources}';

    protected $description = 'Fetch DAM market prices from the configured sources';

    public function handle(PriceIngestor $ingestor): int
    {
        $date = $this->option('date') ? Carbon::parse($this->option('date')) : today();
        $wanted = $this->option('source') ?: array_filter(array_map('trim', (array) config('agri.prices.sources')));
        $classes = config('agri.prices.source_classes');
        $summary = [];

        foreach ($wanted as $name) {
            if (! isset($classes[$name])) {
                $this->warn("Unknown price source: $name");

                continue;
            }
            try {
                /** @var PriceSource $source */
                $source = app($classes[$name]);
                $counts = $ingestor->ingest($source->fetch($date), $source->name());
            } catch (Throwable $e) {
                Log::error('prices.fetch: source failed', ['source' => $name, 'error' => $e->getMessage()]);
                $counts = ['read' => 0, 'stored' => 0, 'skipped' => 0, 'reasons' => [], 'error' => $e->getMessage()];
            }
            $summary[$name] = $counts;
            Log::info('prices.fetch', ['source' => $name] + $counts);
            $this->line(sprintf('%s: read %d, stored %d, skipped %d%s', $name, $counts['read'], $counts['stored'], $counts['skipped'],
                isset($counts['error']) ? ' (failed: '.$counts['error'].')' : ''));
        }

        Cache::forget('prices:reference:v1');
        try {
            app(Audit::class)->record('prices.fetched', null, ['date' => $date->toDateString(), 'sources' => $summary], ['label' => 'prices']);
        } catch (Throwable $e) {
            Log::error('prices.fetch: audit failed', ['error' => $e->getMessage()]);
        }

        return self::SUCCESS;
    }
}
