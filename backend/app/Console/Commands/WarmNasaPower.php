<?php

namespace App\Console\Commands;

use App\Models\Field;
use App\Services\NasaPowerClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Fills the NASA POWER cache for every field, so YieldMax can read it without calling out. */
class WarmNasaPower extends Command
{
    protected $signature = 'agrinest:nasa-power:warm';

    protected $description = 'Cache NASA POWER agro-climate data for every field';

    public function handle(NasaPowerClient $power): int
    {
        $ready = 0;
        Field::query()->select(['id', 'lat', 'lng'])->chunkById(100, function ($fields) use ($power, &$ready) {
            foreach ($fields as $field) {
                try {
                    if ($power->daily($field->lat, $field->lng)) {
                        $ready++;
                    }
                } catch (Throwable $e) {
                    Log::warning('nasa_power.warm failed', ['field' => $field->id, 'error' => $e->getMessage()]);
                }
            }
        });
        $this->info("NASA POWER data ready for $ready fields.");

        return self::SUCCESS;
    }
}
