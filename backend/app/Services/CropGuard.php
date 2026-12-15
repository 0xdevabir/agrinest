<?php

namespace App\Services;

class CropGuard
{
    private const SEVERITIES = ['none', 'low', 'medium', 'high'];

    /** Quality flags from the model service, and what the farmer should do about each. */
    private const RETAKE = [
        'blurry' => ['Hold the phone still and tap the leaf to focus', 'ফোন স্থির রেখে পাতার ওপর ট্যাপ করে ফোকাস করুন'],
        'too_dark' => ['Take the photo in daylight', 'দিনের আলোয় ছবি তুলুন'],
        'too_bright' => ['Avoid direct sun glare on the leaf', 'পাতার ওপর সরাসরি রোদের ঝলক এড়িয়ে তুলুন'],
        'too_small' => ['Move closer so the leaf fills the photo', 'কাছে গিয়ে তুলুন যেন পাতা পুরো ছবি জুড়ে থাকে'],
        'not_a_leaf' => ['Photograph the sick leaf itself, up close', 'অসুস্থ পাতাটির কাছ থেকে ছবি তুলুন'],
    ];

    public function __construct(private NovaClient $nova, private VisionClient $vision) {}

    /**
     * Our own classifier first (ml/, trained on Bangladeshi field photos). If it is not
     * deployed or fails: Nova's vision model, then the colour check. Every answer is a hint
     * for the officer, who gives the verdict.
     *
     * @param  string[]  $paths  absolute paths of the submitted photos
     */
    public function analyze(array $paths, ?string $crop): array
    {
        return $this->withModel($paths, $crop) ?? $this->withVision($paths, $crop) ?? $this->withColorRules($paths);
    }

    private function withModel(array $paths, ?string $crop): ?array
    {
        // The model only knows the crops it was trained on (rice): it would call a potato leaf rice blast.
        if (! $crop || ! in_array($crop, (array) config('services.vision.crops'), true)) {
            return null;
        }
        $reply = $this->vision->predict($paths);
        if (! $reply) {
            return null;
        }

        $predictions = collect($reply['predictions'])->take(3)->map(fn ($p) => [
            'label' => self::canonicalLabel((string) ($p['label'] ?? '')),
            'name_en' => config('agri.diseases.'.self::canonicalLabel((string) ($p['label'] ?? '')).'.en', $p['name_en'] ?? null),
            'name_bn' => config('agri.diseases.'.self::canonicalLabel((string) ($p['label'] ?? '')).'.bn', $p['name_bn'] ?? null),
            'confidence' => round(min(1, max(0, (float) ($p['confidence'] ?? 0))), 4),
        ])->values()->all();

        $top = self::canonicalLabel((string) $reply['label']);
        $unsure = (bool) ($reply['unsure'] ?? false) || ! config("agri.diseases.$top");
        $flags = collect($reply['quality'] ?? [])->flatMap(fn ($q) => (array) ($q['flags'] ?? []))->unique()->values()->all();
        // Unsure answers keep the top guess's severity, so a possible blast still reaches the top of the queue.
        $severity = config("agri.diseases.$top.severity") ?? 'low';
        $d = config('agri.diseases.'.($unsure ? 'unknown' : $top));
        $pct = (int) round(((float) $reply['confidence']) * 100);
        $retake = collect($flags)->map(fn ($f) => self::RETAKE[$f] ?? null)->filter()->values();

        return $this->finish([
            'label' => $unsure ? 'unknown' : $top,
            'name_en' => $d['en'],
            'name_bn' => $d['bn'],
            'confidence' => round(min(1, max(0, (float) $reply['confidence'])), 4),
            'severity' => in_array($severity, self::SEVERITIES, true) ? $severity : 'low',
            'summary_en' => $unsure
                ? 'The AI model is not sure, so the photos went straight to your officer.'
                : "AI model: {$d['en']} ({$pct}% sure). An officer will confirm.",
            'summary_bn' => $unsure
                ? 'AI মডেল নিশ্চিত নয়, তাই ছবিগুলো সরাসরি কর্মকর্তার কাছে গেছে।'
                : "AI মডেল: {$d['bn']} ({$pct}% নিশ্চিত)। কর্মকর্তা নিশ্চিত করবেন।",
            'steps_en' => array_values(array_slice([...$retake->pluck(0)->all(), ...$d['steps_en']], 0, 3)),
            'steps_bn' => array_values(array_slice([...$retake->pluck(1)->all(), ...$d['steps_bn']], 0, 3)),
            'predictions' => $predictions,
            'unsure' => $unsure,
            'quality_flags' => $flags,
            'model_version' => (string) ($reply['model_version'] ?? 'cropguard'),
        ], 'model');
    }

    /** The colour check alone: the last resort when the AI pipeline itself fails. */
    public function colourCheck(array $paths): array
    {
        return $this->withColorRules($paths);
    }

    /**
     * Turns the model's free-text label into one known id, so Outbreak Radar and the review
     * queue see "Rice Blast", "leaf-blast" and "rice_blast" as the same disease.
     */
    public static function canonicalLabel(string $label): string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($label)), '_');
        if ($slug === '') {
            return 'unknown';
        }
        if (config("agri.diseases.$slug")) {
            return $slug;
        }
        foreach ((array) config('outbreak.diseases', []) as $id => $disease) {
            if ($slug === $id || in_array($slug, (array) ($disease['labels'] ?? []), true)) {
                return $id;
            }
        }

        return $slug;
    }

    private function withVision(array $paths, ?string $crop): ?array
    {
        $cropName = $crop ? config("agri.crops.$crop.en", $crop) : 'unknown crop';
        $content = [['type' => 'text', 'text' => "You help agriculture officers in Bangladesh triage crop photos. Crop: {$cropName}. "
            .'Look at the photos and reply with JSON only: {"label": snake_case issue or "healthy" or "unknown", "name_en": string, "name_bn": string, '
            .'"confidence": 0-1, "severity": "none"|"low"|"medium"|"high", "summary_en": one sentence, "summary_bn": one sentence in Bangla, '
            .'"steps_en": up to 3 short actions, "steps_bn": same actions in Bangla}. Follow BRRI/DAE practice. Never give chemical doses. '
            .'If the photos are unclear or not a crop, use label "unknown" with low confidence.']];
        foreach (array_slice($paths, 0, 4) as $path) {
            $mime = mime_content_type($path) ?: 'image/jpeg';
            $content[] = ['type' => 'image_url', 'image_url' => ['url' => "data:$mime;base64,".base64_encode(file_get_contents($path))]];
        }

        $reply = $this->nova->json([['role' => 'user', 'content' => $content]], 'nova_g', 60);
        if (! $reply || empty($reply['label'])) {
            return null;
        }

        $known = config('agri.diseases.unknown');
        $label = self::canonicalLabel((string) $reply['label']);
        $severity = in_array($reply['severity'] ?? null, self::SEVERITIES, true)
            ? $reply['severity']
            : (config("agri.diseases.$label.severity") ?? 'low');

        return $this->finish([
            'label' => $label,
            'name_en' => (string) ($reply['name_en'] ?? $known['en']),
            'name_bn' => (string) ($reply['name_bn'] ?? $known['bn']),
            'confidence' => min(1, max(0, (float) ($reply['confidence'] ?? 0))),
            'severity' => $severity,
            'summary_en' => (string) ($reply['summary_en'] ?? ''),
            'summary_bn' => (string) ($reply['summary_bn'] ?? ''),
            'steps_en' => array_values(array_slice((array) ($reply['steps_en'] ?? []), 0, 3)),
            'steps_bn' => array_values(array_slice((array) ($reply['steps_bn'] ?? []), 0, 3)),
        ], 'nova');
    }

    /** Pixel-colour triage used when vision AI is unavailable. It is only a hint for the officer. */
    private function withColorRules(array $paths): array
    {
        $totals = ['green' => 0, 'yellow' => 0, 'brown' => 0, 'n' => 0];
        foreach ($paths as $path) {
            $raw = @file_get_contents($path);
            $image = $raw ? @imagecreatefromstring($raw) : false;
            if (! $image) {
                continue;
            }
            $small = imagescale($image, 48, 48);
            for ($x = 0; $x < 48; $x++) {
                for ($y = 0; $y < 48; $y++) {
                    $c = imagecolorat($small, $x, $y);
                    [$r, $g, $b] = [($c >> 16) & 255, ($c >> 8) & 255, $c & 255];
                    $totals['n']++;
                    if ($g > $r * 1.05 && $g > $b * 1.1) {
                        $totals['green']++;
                    } elseif ($r > 150 && $g > 130 && $b < $g * 0.7) {
                        $totals['yellow']++;
                    } elseif ($r > $g * 1.15 && $r > $b * 1.3) {
                        $totals['brown']++;
                    }
                }
            }
        }

        $n = max(1, $totals['n']);
        [$green, $yellow, $brown] = [$totals['green'] / $n, $totals['yellow'] / $n, $totals['brown'] / $n];
        $plant = $green + $yellow + $brown;

        [$label, $confidence] = match (true) {
            $plant < 0.35 => ['unknown', 0.2],
            $brown > 0.18 => ['brown_spot', 0.45],
            $yellow > 0.2 => ['leaf_yellowing', 0.45],
            $green > 0.5 => ['healthy', 0.55],
            default => ['unknown', 0.3],
        };
        $d = config("agri.diseases.$label");

        return $this->finish([
            'label' => $label,
            'name_en' => $d['en'],
            'name_bn' => $d['bn'],
            'confidence' => $confidence,
            'severity' => $d['severity'],
            'summary_en' => 'Quick colour check only. An officer will confirm.',
            'summary_bn' => 'শুধু রঙ দেখে প্রাথমিক ধারণা। কর্মকর্তা নিশ্চিত করবেন।',
            'steps_en' => $d['steps_en'],
            'steps_bn' => $d['steps_bn'],
        ], 'color-rules');
    }

    private function finish(array $result, string $source): array
    {
        return $result + [
            'source' => $source,
            'chemical_note_en' => config('agri.chemical_note.en'),
            'chemical_note_bn' => config('agri.chemical_note.bn'),
        ];
    }
}
