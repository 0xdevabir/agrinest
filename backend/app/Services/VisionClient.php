<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Talks to Crop Guard's own classifier (ml/serve). Returns null when it is not configured,
 * down or answers nonsense, so CropGuard can fall back to Nova and then the colour check.
 * After a failure it is skipped for a minute, so a dead service never slows every scan.
 */
class VisionClient
{
    private const DOWN_KEY = 'vision:down';

    public function configured(): bool
    {
        return (bool) config('services.vision.url');
    }

    /** @param string[] $paths absolute photo paths */
    public function predict(array $paths): ?array
    {
        if (! $this->configured() || ! $paths || Cache::has(self::DOWN_KEY)) {
            return null;
        }

        try {
            $request = Http::timeout((int) config('services.vision.timeout', 15))->retry(2, 500, throw: false)->acceptJson();
            if ($token = config('services.vision.token')) {
                $request = $request->withToken($token);
            }
            foreach (array_slice($paths, 0, 6) as $i => $path) {
                $request = $request->attach('photos', (string) file_get_contents($path), "photo$i.jpg");
            }
            $response = $request->post(rtrim((string) config('services.vision.url'), '/').'/predict');
        } catch (Throwable $e) {
            return $this->down($e->getMessage());
        }

        $body = $response->json();
        if (! $response->successful() || ! is_array($body) || ! isset($body['label'], $body['confidence']) || ! is_array($body['predictions'] ?? null)) {
            return $this->down('status '.$response->status());
        }

        return $body;
    }

    private function down(string $why): null
    {
        Log::warning('vision.unavailable', ['reason' => $why]);
        Cache::put(self::DOWN_KEY, true, 60);

        return null;
    }
}
