<?php

namespace App\Services\Assistant;

use Illuminate\Support\Facades\Cache;

/**
 * The curated knowledge base behind Krishi Bondhu: short entries in resources/knowledge/*.md, each
 * citing BRRI/DAE/BARI/BAMIS. Retrieval is Okapi BM25 over Bangla-aware tokens (suffix stripping,
 * keywords weighted above body text). The index is built once per content version and cached.
 */
class KnowledgeBase
{
    private const K1 = 1.4;

    private const B = 0.6;

    /** Title and keyword tokens count this many times more than body tokens. */
    private const FIELD_WEIGHT = ['keywords' => 3, 'title' => 3, 'body' => 1];

    private ?array $index = null;

    public function __construct(private ?string $dir = null)
    {
        $this->dir ??= resource_path('knowledge');
    }

    /** @return array<string, array> every entry, keyed by id */
    public function entries(): array
    {
        return $this->index()['entries'];
    }

    public function find(string $id): ?array
    {
        return $this->entries()[$id] ?? null;
    }

    /** True when the token appears anywhere in the knowledge base (used for the off-topic check). */
    public function knows(string $token): bool
    {
        return isset($this->index()['df'][$token]);
    }

    /**
     * Top entries for a question. A matching crop gives a small boost, never a match on its own.
     *
     * @return list<array{entry: array, score: float}>
     */
    public function search(string $query, ?string $crop = null, int $limit = 4): array
    {
        $index = $this->index();
        $terms = array_count_values(Tokenizer::tokens($query));
        if (! $terms) {
            return [];
        }
        $n = count($index['docs']);
        $scores = [];
        foreach ($index['docs'] as $id => $doc) {
            $score = 0.0;
            foreach ($terms as $term => $qf) {
                $tf = $doc['tf'][$term] ?? 0;
                if (! $tf) {
                    continue;
                }
                $df = $index['df'][$term];
                $idf = log(1 + ($n - $df + 0.5) / ($df + 0.5));
                $norm = $tf * (self::K1 + 1) / ($tf + self::K1 * (1 - self::B + self::B * $doc['len'] / $index['avg_len']));
                $score += $idf * $norm * min($qf, 2);
            }
            if ($score > 0 && $crop && in_array($crop, $index['entries'][$id]['crops'], true)) {
                $score *= 1.25;
            }
            if ($score > 0) {
                $scores[$id] = $score;
            }
        }
        arsort($scores);

        return array_map(
            fn ($id) => ['entry' => $index['entries'][$id], 'score' => round($scores[$id], 3)],
            array_slice(array_keys($scores), 0, $limit),
        );
    }

    private function index(): array
    {
        if ($this->index !== null) {
            return $this->index;
        }
        $files = glob($this->dir.'/*.md') ?: [];
        sort($files);
        $version = md5(implode('|', array_map(fn ($f) => basename($f).':'.filemtime($f).':'.filesize($f), $files)));

        return $this->index = Cache::rememberForever("assistant:kb:$version", fn () => $this->build($files));
    }

    private function build(array $files): array
    {
        $entries = [];
        $docs = [];
        $df = [];
        foreach ($files as $file) {
            $entry = self::parse((string) file_get_contents($file), basename($file, '.md'));
            $tf = [];
            foreach (['keywords' => implode(' ', $entry['keywords']), 'title' => $entry['title_bn'].' '.$entry['title_en'], 'body' => $entry['body_bn'].' '.$entry['body_en']] as $part => $text) {
                foreach (Tokenizer::tokens($text) as $token) {
                    $tf[$token] = ($tf[$token] ?? 0) + self::FIELD_WEIGHT[$part];
                }
            }
            foreach (array_keys($tf) as $token) {
                $df[$token] = ($df[$token] ?? 0) + 1;
            }
            $entries[$entry['id']] = $entry;
            $docs[$entry['id']] = ['tf' => $tf, 'len' => array_sum($tf)];
        }
        $avg = $docs ? array_sum(array_column($docs, 'len')) / count($docs) : 1;

        return ['entries' => $entries, 'docs' => $docs, 'df' => $df, 'avg_len' => max(1, $avg)];
    }

    /** Front matter (key: value lines between ---) then "## bn" and "## en" sections. */
    public static function parse(string $raw, string $fallbackId): array
    {
        $meta = [];
        $body = $raw;
        if (preg_match('/\A---\s*\n(.*?)\n---\s*\n(.*)\z/s', $raw, $m)) {
            foreach (explode("\n", $m[1]) as $line) {
                if (str_contains($line, ':')) {
                    [$k, $v] = explode(':', $line, 2);
                    $meta[trim($k)] = trim($v);
                }
            }
            $body = $m[2];
        }
        $sections = ['bn' => '', 'en' => ''];
        foreach (preg_split('/^##\s*/m', $body, -1, PREG_SPLIT_NO_EMPTY) as $section) {
            [$head, $text] = array_pad(explode("\n", $section, 2), 2, '');
            $key = strtolower(trim($head));
            if (isset($sections[$key])) {
                $sections[$key] = trim(preg_replace('/\s+/u', ' ', $text));
            }
        }
        $list = fn (string $key) => array_values(array_filter(array_map('trim', explode(',', $meta[$key] ?? '')), 'strlen'));
        $url = $meta['url'] ?? '';

        return [
            'id' => $meta['id'] ?? $fallbackId,
            'title_bn' => $meta['title_bn'] ?? $fallbackId,
            'title_en' => $meta['title_en'] ?? $fallbackId,
            'crops' => $list('crops'),
            'keywords' => $list('keywords'),
            'source' => $meta['source'] ?? '',
            'url' => $url ?: null,
            'chemical' => in_array(strtolower($meta['chemical'] ?? 'no'), ['yes', 'true', '1'], true),
            'body_bn' => $sections['bn'],
            'body_en' => $sections['en'],
        ];
    }
}
