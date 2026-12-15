<?php

namespace App\Services\Disaster;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Damage photos and voice notes on the PRIVATE disk only (storage/app/private), served through an
 * authenticated route. Photos are decoded and re-encoded with GD: that drops every EXIF/GPS tag and
 * any payload hidden after the image data, and caps the size.
 */
class PrivateMedia
{
    public function disk(): Filesystem
    {
        return Storage::disk(config('disaster.photos.disk'));
    }

    /** Stores one photo as a clean JPEG and returns its private path. */
    public function storePhoto(UploadedFile $file, string $dir): string
    {
        $bytes = (string) file_get_contents($file->getRealPath());
        $image = @imagecreatefromstring($bytes);
        if (! $image) {
            throw ValidationException::withMessages(['photos' => __('disaster.photo_unreadable')]);
        }
        $image = $this->upright($image, $file->getRealPath());

        $max = (int) config('disaster.photos.max_side');
        [$w, $h] = [imagesx($image), imagesy($image)];
        $scale = min(1, $max / max($w, $h));
        if ($scale < 1) {
            $resized = imagescale($image, max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale)));
            imagedestroy($image);
            $image = $resized;
        }

        ob_start();
        imagejpeg($image, null, (int) config('disaster.photos.quality'));
        $jpeg = (string) ob_get_clean();
        imagedestroy($image);

        $path = trim($dir, '/').'/'.Str::uuid().'.jpg';
        $this->disk()->put($path, $jpeg);

        return $path;
    }

    public function storeVoice(UploadedFile $file, string $dir): string
    {
        $ext = match ($file->getMimeType()) {
            'audio/ogg' => 'ogg',
            'audio/mp4', 'audio/x-m4a', 'audio/aac' => 'm4a',
            'audio/mpeg' => 'mp3',
            'audio/wav', 'audio/x-wav' => 'wav',
            default => 'webm',
        };

        return $file->storeAs(trim($dir, '/'), Str::uuid().'.'.$ext, config('disaster.photos.disk'));
    }

    public function delete(array $paths): void
    {
        $paths = array_values(array_filter($paths));
        if ($paths) {
            $this->disk()->delete($paths);
        }
    }

    /** Phone cameras store rotation in EXIF; apply it before EXIF is thrown away. */
    private function upright(\GdImage $image, string $path): \GdImage
    {
        if (! function_exists('exif_read_data')) {
            return $image;
        }
        $exif = @exif_read_data($path);
        $angle = [3 => 180, 6 => -90, 8 => 90][(int) ($exif['Orientation'] ?? 1)] ?? 0;
        if (! $angle) {
            return $image;
        }
        $rotated = imagerotate($image, $angle, 0);
        if (! $rotated) {
            return $image;
        }
        imagedestroy($image);

        return $rotated;
    }
}
