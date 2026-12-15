<?php

namespace App\Console\Commands;

use App\Models\Scan;
use App\Services\ScanPhotos;
use Illuminate\Console\Command;

/**
 * Officer-confirmed scans as training data for the next Crop Guard model.
 *
 * Writes <dir>/labels.csv (one row per photo: the AI's label and the officer's) and copies
 * each photo into <dir>/<officer_label>/, the folder-per-class layout ml/prepare_data.py
 * reads from ml/data/raw/folders/<name>/. Only scans where the officer named a diagnosis
 * are exported; photos are the private, EXIF-free copies. Farmer names and phones are not.
 */
class ExportLabels extends Command
{
    protected $signature = 'agrinest:export-labels {dir : output folder} {--since= : only scans reviewed on or after this date}';

    protected $description = 'Export officer-labelled scan photos for retraining the Crop Guard model';

    public function handle(ScanPhotos $photos): int
    {
        $dir = rtrim($this->argument('dir'), '/');
        if (! is_dir($dir) && ! mkdir($dir, 0775, true)) {
            $this->error("Cannot create $dir");

            return self::FAILURE;
        }

        $csv = fopen("$dir/labels.csv", 'w');
        fputcsv($csv, ['scan_id', 'photo', 'officer_label', 'ai_label', 'ai_confidence', 'ai_source', 'model_version', 'agrees', 'verdict', 'crop', 'district', 'reviewed_at']);
        [$rows, $agree] = [0, 0];

        Scan::query()->where('status', 'reviewed')->whereNotNull('officer_label')
            ->when($this->option('since'), fn ($q, $since) => $q->where('reviewed_at', '>=', $since))
            ->with('photos', 'cycle:id,crop', 'field:id,district')
            ->chunkById(200, function ($scans) use ($csv, $dir, $photos, &$rows, &$agree) {
                foreach ($scans as $scan) {
                    $ai = $scan->ai ?? [];
                    $same = ($ai['label'] ?? null) === $scan->officer_label;
                    $agree += $same ? 1 : 0;
                    foreach ($scan->photos as $i => $photo) {
                        $path = $photos->path($photo->path);
                        if (! $path) {
                            continue;
                        }
                        $name = "{$scan->officer_label}/scan{$scan->id}_{$i}.jpg";
                        @mkdir("$dir/{$scan->officer_label}", 0775, true);
                        copy($path, "$dir/$name");
                        fputcsv($csv, [$scan->id, $name, $scan->officer_label, $ai['label'] ?? null, $ai['confidence'] ?? null, $ai['source'] ?? null,
                            $ai['model_version'] ?? null, $same ? 1 : 0, $scan->verdict, $scan->cycle?->crop, $scan->field?->district, $scan->reviewed_at?->toIso8601String()]);
                        $rows++;
                    }
                }
            });
        fclose($csv);

        $scans = Scan::where('status', 'reviewed')->whereNotNull('officer_label')->count();
        $this->info("Exported $rows photos from $scans officer-labelled scans to $dir. AI and officer agreed on $agree scans.");

        return self::SUCCESS;
    }
}
