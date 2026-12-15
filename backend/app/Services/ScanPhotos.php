<?php

namespace App\Services;

use App\Models\Scan;
use App\Models\ScanPhoto;
use App\Services\Disaster\PrivateMedia;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * Scan photos live on the private disk, re-encoded without EXIF/GPS (same pipeline as
 * damage photos). Browsers load them through short-lived signed URLs, because an <img>
 * cannot send the bearer token. Photos stored before this change sit on the public disk;
 * they are still read from there until `agrinest:scans:privatize` moves them.
 */
class ScanPhotos
{
    /** Minutes a signed photo URL stays valid. */
    public const URL_TTL_MINUTES = 60;

    public function __construct(private PrivateMedia $media) {}

    public function store(UploadedFile $file, int $fieldId): string
    {
        return $this->media->storePhoto($file, "scans/{$fieldId}");
    }

    /** Absolute local path of a stored photo, wherever it lives. Null if the file is gone. */
    public function path(string $relative): ?string
    {
        foreach ([$this->media->disk(), Storage::disk('public')] as $disk) {
            if ($disk->exists($relative)) {
                return $disk->path($relative);
            }
        }

        return null;
    }

    /** @param string[] $paths */
    public function delete(array $paths): void
    {
        $paths = array_values(array_filter($paths));
        if (! $paths) {
            return;
        }
        $this->media->delete($paths);
        Storage::disk('public')->delete($paths);
    }

    public function url(Scan $scan, ScanPhoto $photo): string
    {
        return URL::temporarySignedRoute(
            'scans.photo',
            now()->addMinutes(self::URL_TTL_MINUTES)->startOfMinute(),
            ['scan' => $scan->id, 'photo' => $photo->id],
            absolute: false,
        );
    }
}
