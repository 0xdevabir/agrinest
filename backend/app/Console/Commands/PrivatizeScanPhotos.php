<?php

namespace App\Console\Commands;

use App\Models\ScanPhoto;
use App\Services\ScanPhotos;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Scan photos used to be stored on the public disk, where /storage/... served them to anyone
 * with the link, EXIF/GPS included. This moves each one to the private disk, re-encoded
 * without metadata, and deletes the public copy. Safe to run again: moved photos are skipped.
 */
class PrivatizeScanPhotos extends Command
{
    protected $signature = 'agrinest:scans:privatize';

    protected $description = 'Move old scan photos from the public disk to the private disk, stripping EXIF/GPS';

    public function handle(ScanPhotos $photos): int
    {
        $public = Storage::disk('public');
        [$moved, $missing, $broken] = [0, 0, 0];

        ScanPhoto::query()->with('scan:id,field_id')->chunkById(200, function ($rows) use ($public, $photos, &$moved, &$missing, &$broken) {
            foreach ($rows as $photo) {
                if (! $public->exists($photo->path)) {
                    $missing += $photos->path($photo->path) ? 0 : 1;

                    continue;
                }
                try {
                    $file = new UploadedFile($public->path($photo->path), basename($photo->path), null, null, true);
                    $new = $photos->store($file, (int) $photo->scan->field_id);
                } catch (ValidationException) {
                    $broken++;

                    continue;
                }
                $old = $photo->path;
                $photo->update(['path' => $new]);
                $public->delete($old);
                $moved++;
            }
        });

        $this->info("Scan photos: {$moved} moved to private storage, {$missing} missing, {$broken} unreadable (left in place).");

        return self::SUCCESS;
    }
}
