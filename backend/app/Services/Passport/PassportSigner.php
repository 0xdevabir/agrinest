<?php

namespace App\Services\Passport;

/**
 * Seals a passport snapshot: SHA-256 over canonical JSON, then an HMAC-SHA256 of that hash
 * with the app key (the same key the audit chain signs with), domain-separated so a passport
 * signature can never be replayed as an audit signature or the other way round.
 *
 * Canonical JSON: object keys sorted ascending at every level, list order kept, UTF-8 without
 * escaping, no whitespace, numbers in PHP's shortest round-trip form. A lender can recompute
 * the hash from the JSON it received; only AgriNest can produce the signature.
 */
class PassportSigner
{
    public const ALGORITHM = 'sha256(canonical_json); hmac-sha256(app_key, "agrinest-passport|" + hash)';

    public function canonical(mixed $value): string
    {
        return json_encode($this->sortKeys($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    public function hash(array $snapshot): string
    {
        return hash('sha256', $this->canonical($snapshot));
    }

    public function sign(string $hash): string
    {
        return hash_hmac('sha256', 'agrinest-passport|'.$hash, (string) config('app.key'));
    }

    /** @return array{hash: string, hash_matches: bool, signature_valid: bool} */
    public function check(array $snapshot, ?string $claimedHash, ?string $signature): array
    {
        $hash = $this->hash($snapshot);

        return [
            'hash' => $hash,
            'hash_matches' => $claimedHash === null || hash_equals($hash, strtolower($claimedHash)),
            'signature_valid' => $signature !== null && hash_equals($this->sign($hash), strtolower($signature)),
        ];
    }

    private function sortKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(fn ($v) => $this->sortKeys($v), $value);
    }
}
