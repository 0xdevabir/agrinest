<?php

namespace App\Services\Passport;

/**
 * Farm Reliability Score (0–100): a weighted sum of six rule-based components, each scored
 * 0–100 from facts in the farm record and each with a Bangla/English explanation.
 *
 * It is deliberately simple and explainable. It is NOT a credit decision, and it never reads
 * protected or proxy attributes (name, gender, age, religion, phone, village, farm size,
 * exact location). Farm size is left out on purpose so smallholders are not marked down.
 * A component with no data scores the configured neutral value instead of zero.
 */
class ReliabilityScore
{
    /**
     * @param array{
     *   has_location: bool, fields_mapped: int, fields_with_cycles: int, harvested: int,
     *   harvested_with_yield: int, scans: int, has_verifier: bool,
     *   harvested_seasons: int, yield_ratios: list<float>,
     *   guidance: list<array{done: bool, days: float|null}>,
     *   scans_reviewed: int, deals_completed: int, listings_withdrawn: int
     * } $f
     */
    public function compute(array $f): array
    {
        $weights = config('passport.weights');
        $neutral = (int) config('passport.neutral_score', 50);
        $parts = [
            'completeness' => $this->completeness($f),
            'history' => $this->history($f),
            'yield_consistency' => $this->yieldConsistency($f, $neutral),
            'disease_response' => $this->diseaseResponse($f, $neutral),
            'officer_verified' => $this->officerVerified($f, $neutral),
            'market_reliability' => $this->marketReliability($f, $neutral),
        ];

        $totalWeight = max(1, array_sum($weights));
        $components = [];
        $sum = 0.0;
        foreach ($parts as $id => $part) {
            $weight = (int) ($weights[$id] ?? 0);
            $score = (int) round(max(0, min(100, $part['score'])));
            $points = round($score * $weight / $totalWeight, 1);
            $sum += $points;
            $components[] = [
                'id' => $id,
                'weight' => $weight,
                'score' => $score,
                'points' => $points,
                'has_data' => $part['has_data'],
                'label' => self::LABELS[$id],
                'explain' => self::EXPLAIN[$id],
                'detail' => $part['detail'],
            ];
        }
        $total = (int) round($sum);

        return [
            'total' => $total,
            'band' => $this->band($total),
            'components' => $components,
            'method' => [
                'bn' => 'প্রতিটি অংশ ০–১০০ নম্বর পায়; ওজন অনুযায়ী যোগ করে মোট স্কোর। তথ্য না থাকলে অংশটি নিরপেক্ষ '.Bn::digits($neutral).' পায়।',
                'en' => "Each component scores 0–100; the total is their weighted sum. A component with no data gets a neutral $neutral.",
            ],
            'not_used' => config('passport.not_used'),
            'is_credit_decision' => false,
        ];
    }

    private const LABELS = [
        'completeness' => ['bn' => 'রেকর্ডের পূর্ণতা', 'en' => 'Record completeness'],
        'history' => ['bn' => 'মৌসুমের ইতিহাস', 'en' => 'Seasons of history'],
        'yield_consistency' => ['bn' => 'ফলনের ধারাবাহিকতা', 'en' => 'Yield consistency'],
        'disease_response' => ['bn' => 'রোগে দ্রুত সাড়া', 'en' => 'Disease response'],
        'officer_verified' => ['bn' => 'কর্মকর্তা-যাচাইকৃত', 'en' => 'Officer-verified share'],
        'market_reliability' => ['bn' => 'বাজারে নির্ভরযোগ্যতা', 'en' => 'Market reliability'],
    ];

    private const EXPLAIN = [
        'completeness' => ['bn' => 'জমি ম্যাপ করা, ফসলের হিসাব, ফলন লেখা, স্ক্যান আর এজেন্ট/কর্মকর্তার সংযোগ কতটা পূর্ণ।', 'en' => 'How complete the record is: mapped land, crop records, yields entered, scans and a linked agent or officer.'],
        'history' => ['bn' => 'কতগুলো মৌসুমের কাটা ফসলের রেকর্ড আছে। বেশি মৌসুম মানে বেশি প্রমাণ।', 'en' => 'How many harvested seasons are on record. More seasons mean more evidence.'],
        'yield_consistency' => ['bn' => 'জেলার গড় ফলনের তুলনায় ফলন কেমন এবং মৌসুম থেকে মৌসুমে কতটা স্থির।', 'en' => 'Yield against the district baseline for the same crop, and how steady it is season to season.'],
        'disease_response' => ['bn' => 'কর্মকর্তার পরামর্শ কত অংশ পালন হয়েছে এবং স্ক্যান থেকে কাজ শেষ করতে কত দিন লেগেছে।', 'en' => 'Share of officer guidance marked done, and days from the scan to the guidance being done.'],
        'officer_verified' => ['bn' => 'ফসলের স্ক্যানের কত অংশ সরকারি কৃষি কর্মকর্তা দেখে নিশ্চিত করেছেন।', 'en' => 'Share of crop scans reviewed and confirmed by a government agriculture officer.'],
        'market_reliability' => ['bn' => 'AgriNest বাজারে সম্পন্ন বিক্রি বনাম বিক্রি ছাড়া তুলে নেওয়া তালিকা।', 'en' => 'Deals completed on the AgriNest market against listings withdrawn without a sale.'],
    ];

    private function band(int $total): array
    {
        return match (true) {
            $total >= 75 => ['id' => 'strong', 'bn' => 'শক্তিশালী রেকর্ড', 'en' => 'Strong record'],
            $total >= 55 => ['id' => 'good', 'bn' => 'ভালো রেকর্ড', 'en' => 'Good record'],
            $total >= 35 => ['id' => 'building', 'bn' => 'রেকর্ড তৈরি হচ্ছে', 'en' => 'Record building'],
            default => ['id' => 'thin', 'bn' => 'রেকর্ড এখনো কম', 'en' => 'Thin record'],
        };
    }

    private function completeness(array $f): array
    {
        $checks = [
            (bool) $f['has_location'],
            $f['fields_mapped'] > 0,
            $f['fields_mapped'] > 0 && $f['fields_with_cycles'] >= $f['fields_mapped'],
            $f['harvested'] > 0 && $f['harvested_with_yield'] >= $f['harvested'],
            $f['scans'] > 0,
            (bool) $f['has_verifier'],
        ];
        $met = count(array_filter($checks));

        return [
            'score' => 100 * $met / count($checks),
            'has_data' => true,
            'detail' => ['bn' => Bn::digits($met).'/'.Bn::digits(count($checks)).' টি শর্ত পূরণ', 'en' => "$met of ".count($checks).' checks met'],
        ];
    }

    private function history(array $f): array
    {
        $n = (int) $f['harvested_seasons'];
        $full = max(1, (int) config('passport.full_history_seasons', 4));

        return [
            'score' => 100 * min($n, $full) / $full,
            'has_data' => $n > 0,
            'detail' => ['bn' => Bn::digits($n).' টি কাটা মৌসুম (পূর্ণ নম্বর '.Bn::digits($full).' টিতে)', 'en' => "$n harvested season".($n === 1 ? '' : 's')." (full marks at $full)"],
        ];
    }

    /** 60% level (mean ratio to baseline, capped at 1) + 40% steadiness (1 − coefficient of variation). */
    private function yieldConsistency(array $f, int $neutral): array
    {
        $r = array_values(array_filter($f['yield_ratios'], fn ($x) => $x > 0));
        if (! $r) {
            return ['score' => $neutral, 'has_data' => false, 'detail' => ['bn' => 'ফলনের তথ্য নেই (নিরপেক্ষ নম্বর)', 'en' => 'No yields recorded yet (neutral)']];
        }
        $mean = array_sum($r) / count($r);
        $level = min(1.0, $mean);
        $steady = 1.0;
        if (count($r) > 1) {
            $var = array_sum(array_map(fn ($x) => ($x - $mean) ** 2, $r)) / count($r);
            $steady = max(0.0, 1 - sqrt($var) / max(0.01, $mean));
        } else {
            $steady = 0.7; // one season says little about steadiness
        }
        $pct = (int) round($mean * 100);

        return [
            'score' => 100 * (0.6 * $level + 0.4 * $steady),
            'has_data' => true,
            'detail' => ['bn' => 'গড়ে জেলার মানের '.Bn::digits($pct).'%, '.Bn::digits(count($r)).' মৌসুম', 'en' => "On average $pct% of the district baseline over ".count($r).' season'.(count($r) === 1 ? '' : 's')],
        ];
    }

    /** 50% share of guidance done + 50% speed of the done ones. */
    private function diseaseResponse(array $f, int $neutral): array
    {
        $g = $f['guidance'];
        if (! $g) {
            return ['score' => $neutral, 'has_data' => false, 'detail' => ['bn' => 'কোনো পরামর্শ আসেনি (নিরপেক্ষ নম্বর)', 'en' => 'No officer guidance yet (neutral)']];
        }
        $done = array_values(array_filter($g, fn ($x) => $x['done']));
        $share = count($done) / count($g);
        ['fast_days' => $fast, 'slow_days' => $slow] = config('passport.response');
        $days = array_values(array_filter(array_map(fn ($x) => $x['days'], $done), fn ($d) => $d !== null));
        $speed = $days ? array_sum(array_map(fn ($d) => max(0, min(1, ($slow - $d) / max(1, $slow - $fast))), $days)) / count($days) : 0.0;
        $median = $days ? self::median($days) : null;
        $pct = (int) round($share * 100);

        return [
            'score' => 100 * (0.5 * $share + 0.5 * $speed),
            'has_data' => true,
            'detail' => [
                'bn' => Bn::digits($pct).'% পরামর্শ পালন'.($median !== null ? ', মাঝামাঝি '.Bn::digits(round($median, 1)).' দিনে' : ''),
                'en' => "$pct% of guidance done".($median !== null ? ', median '.round($median, 1).' days' : ''),
            ],
        ];
    }

    private function officerVerified(array $f, int $neutral): array
    {
        if ($f['scans'] <= 0) {
            return ['score' => $neutral, 'has_data' => false, 'detail' => ['bn' => 'কোনো স্ক্যান নেই (নিরপেক্ষ নম্বর)', 'en' => 'No scans yet (neutral)']];
        }
        $share = $f['scans_reviewed'] / $f['scans'];

        return [
            'score' => 100 * $share,
            'has_data' => true,
            'detail' => ['bn' => Bn::digits($f['scans']).' টির মধ্যে '.Bn::digits($f['scans_reviewed']).' টি যাচাইকৃত', 'en' => "{$f['scans_reviewed']} of {$f['scans']} scans verified"],
        ];
    }

    private function marketReliability(array $f, int $neutral): array
    {
        $done = (int) $f['deals_completed'];
        $withdrawn = (int) $f['listings_withdrawn'];
        if ($done + $withdrawn === 0) {
            return ['score' => $neutral, 'has_data' => false, 'detail' => ['bn' => 'বাজারে লেনদেন নেই (নিরপেক্ষ নম্বর)', 'en' => 'No market activity yet (neutral)']];
        }

        return [
            'score' => 100 * $done / ($done + $withdrawn),
            'has_data' => true,
            'detail' => ['bn' => Bn::digits($done).' টি বিক্রি সম্পন্ন, '.Bn::digits($withdrawn).' টি তালিকা তুলে নেওয়া', 'en' => "$done deal".($done === 1 ? '' : 's')." completed, $withdrawn listing".($withdrawn === 1 ? '' : 's').' withdrawn'],
        ];
    }

    public static function median(array $xs): float
    {
        sort($xs);
        $n = count($xs);
        $mid = intdiv($n, 2);

        return $n % 2 ? (float) $xs[$mid] : ($xs[$mid - 1] + $xs[$mid]) / 2;
    }
}
