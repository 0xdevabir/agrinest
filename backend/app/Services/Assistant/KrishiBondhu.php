<?php

namespace App\Services\Assistant;

use App\Services\NovaClient;

/**
 * Krishi Bondhu answers a farmer's question from the curated knowledge base and their own farm
 * context. The model only words the answer; the guardrails decide what may be said, and every
 * citation is rebuilt from the knowledge base so a source can never be invented.
 *
 * Modes: ai (Nova answered), cached (Nova failed: best-matching entries shown, labelled),
 * guardrail (a dose request: refused without calling the model), off_topic (refused politely).
 */
class KrishiBondhu
{
    private const MAX_CHARS = 900;

    /** Below this BM25 score a match is too weak to answer from on its own. */
    private const STRONG_MATCH = 4.0;

    public function __construct(private KnowledgeBase $kb, private Guardrails $guard, private NovaClient $nova) {}

    /** @return array{answer_bn: string, answer_en: string, citations: list<array>, confidence: string, needs_officer: bool, safety_flags: list<string>, mode: string} */
    public function answer(string $question, array $facts): array
    {
        $crop = $facts['crop']['id'] ?? null;
        $hits = $this->kb->search($question, $crop);
        $best = $hits[0]['score'] ?? 0.0;

        if (! $this->guard->looksAgricultural($question) && $best < self::STRONG_MATCH / 2) {
            return $this->finish($this->offTopic(), $question, $hits);
        }
        if ($this->guard->isDoseRequest($question)) {
            return $this->finish($this->doseRefusal($hits), $question, $hits);
        }

        $result = $this->askNova($question, $facts, $hits) ?? $this->cached($hits, $facts);

        return $this->finish($result, $question, $hits);
    }

    private function askNova(string $question, array $facts, array $hits): ?array
    {
        $messages = [
            ['role' => 'system', 'content' => $this->systemPrompt()],
            ['role' => 'user', 'content' => json_encode([
                'question' => $question,
                'farm' => $facts,
                'knowledge' => array_map(fn ($h) => [
                    'id' => $h['entry']['id'],
                    'title' => $h['entry']['title_bn'],
                    'source' => $h['entry']['source'],
                    'text_bn' => $h['entry']['body_bn'],
                    'text_en' => $h['entry']['body_en'],
                ], $hits),
            ], JSON_UNESCAPED_UNICODE)],
        ];

        // One retry, only when the first attempt failed fast (connection refused, 5xx): a full
        // timeout is not retried, so the farmer waits at most ~40 s before the cached answer.
        $started = microtime(true);
        $out = $this->nova->json($messages, 'nova_c', 25);
        if ($out === null && microtime(true) - $started < 8) {
            $out = $this->nova->json($messages, 'nova_c', 15);
        }
        if (! is_array($out) || ! is_string($out['answer_bn'] ?? null) || trim($out['answer_bn']) === '') {
            return null;
        }
        if (($out['off_topic'] ?? false) === true) {
            return $this->offTopic();
        }

        $ids = array_values(array_filter((array) ($out['sources'] ?? $out['citations'] ?? []), 'is_string'));
        $allowed = array_column(array_column($hits, 'entry'), null, 'id');
        $cited = array_values(array_intersect_key($allowed, array_flip($ids)));
        $confidence = in_array($out['confidence'] ?? null, ['low', 'medium', 'high'], true) ? $out['confidence'] : 'medium';
        if (! $hits) {
            $confidence = 'low'; // nothing in the knowledge base backs this answer
        }

        return [
            'answer_bn' => trim($out['answer_bn']),
            'answer_en' => trim((string) ($out['answer_en'] ?? '')),
            'entries' => $cited ?: array_slice(array_column($hits, 'entry'), 0, 1),
            'confidence' => $confidence,
            'needs_officer' => (bool) ($out['needs_officer'] ?? false) || $confidence === 'low',
            'safety_flags' => [],
            'mode' => 'ai',
        ];
    }

    /** Nova is down: the best entries, word for word, under a visible "cached answer" label. */
    private function cached(array $hits, array $facts): array
    {
        if (! $hits) {
            return [
                'answer_bn' => 'এই মুহূর্তে উত্তর তৈরি করা যাচ্ছে না। আপনার প্রশ্নটি কৃষি অফিসারকে পাঠাতে পারেন, অথবা ১৬১২৩ নম্বরে কৃষি কল সেন্টারে ফোন করুন।',
                'answer_en' => 'An answer cannot be prepared right now. You can send your question to the agriculture officer, or call the Krishi Call Centre at 16123.',
                'entries' => [], 'confidence' => 'low', 'needs_officer' => true, 'safety_flags' => [], 'mode' => 'cached',
            ];
        }
        $top = array_slice(array_filter($hits, fn ($h) => $h['score'] >= $hits[0]['score'] * 0.6), 0, 2);
        $entries = array_column($top, 'entry');
        $bn = implode("\n\n", array_map(fn ($e) => $e['title_bn'].': '.$e['body_bn'], $entries));
        $en = implode("\n\n", array_map(fn ($e) => $e['title_en'].': '.$e['body_en'], $entries));
        if ($alert = ($facts['weather']['alerts_bn'][0] ?? null)) {
            $bn .= "\n\nআপনার জমির আবহাওয়া: ".$alert;
            $en .= "\n\nYour field's weather: ".($facts['weather']['alerts_en'][0] ?? '');
        }

        return [
            'answer_bn' => $bn,
            'answer_en' => $en,
            'entries' => $entries,
            'confidence' => $hits[0]['score'] >= self::STRONG_MATCH ? 'medium' : 'low',
            'needs_officer' => $hits[0]['score'] < self::STRONG_MATCH,
            'safety_flags' => [],
            'mode' => 'cached',
        ];
    }

    private function doseRefusal(array $hits): array
    {
        $entry = $hits[0]['entry'] ?? null;
        $bn = 'দুঃখিত, কৃষি বন্ধু কোনো কীটনাশক, ছত্রাকনাশক বা সারের মাত্রা বলে না। ভুল মাত্রা ফসল, আপনার স্বাস্থ্য ও পরিবেশের ক্ষতি করতে পারে। সঠিক ওষুধ ও মাত্রা আপনার স্থানীয় কৃষি অফিসার বা ১৬১২৩ নম্বরে কৃষি কল সেন্টার থেকে জেনে নিন, এবং বোতলের লেবেল মেনে চলুন।';
        $en = 'Sorry, Krishi Bondhu never gives pesticide, fungicide or fertiliser doses: a wrong dose can harm the crop, your health and the environment. Get the right product and dose from your local agriculture officer or the Krishi Call Centre (16123), and follow the label.';
        if ($entry) {
            $bn .= "\n\n".$entry['title_bn'].': '.$entry['body_bn'];
            $en .= "\n\n".$entry['title_en'].': '.$entry['body_en'];
        }

        return [
            'answer_bn' => $bn,
            'answer_en' => $en,
            'entries' => array_filter([$entry, $this->kb->find('pesticide-safety')]),
            'confidence' => 'high',
            'needs_officer' => true,
            'safety_flags' => ['dose_request', 'chemical'],
            'mode' => 'guardrail',
        ];
    }

    private function offTopic(): array
    {
        return [
            'answer_bn' => 'দুঃখিত, আমি শুধু চাষাবাদ, ফসলের রোগ-পোকা, আবহাওয়া আর ফসল বিক্রি নিয়ে সাহায্য করতে পারি। আপনার জমি বা ফসল নিয়ে প্রশ্ন করুন।',
            'answer_en' => 'Sorry, I can only help with farming: crops, pests and diseases, weather and selling your harvest. Please ask about your land or crops.',
            'entries' => [], 'confidence' => 'high', 'needs_officer' => false, 'safety_flags' => ['off_topic'], 'mode' => 'off_topic',
        ];
    }

    /** The last word is always the guardrails': strip doses, add the officer line, cap the length. */
    private function finish(array $r, string $question, array $hits): array
    {
        $flags = $r['safety_flags'];
        if ($r['mode'] !== 'off_topic') {
            [$r['answer_bn'], $bnRemoved] = $this->guard->stripDoses($r['answer_bn']);
            [$r['answer_en'], $enRemoved] = $this->guard->stripDoses($r['answer_en']);
            if ($bnRemoved || $enRemoved) {
                $flags[] = 'dose_removed';
            }
            $chemical = in_array('chemical', $flags, true)
                || $this->guard->mentionsChemical($question)
                || $this->guard->mentionsChemical($r['answer_bn'])
                || collect($r['entries'])->contains('chemical', true);
            if ($chemical) {
                $flags[] = 'chemical';
                $r['answer_bn'] = $this->guard->withConfirm($this->cap($r['answer_bn']), 'bn');
                $r['answer_en'] = $this->guard->withConfirm($this->cap($r['answer_en']), 'en');
            } else {
                $r['answer_bn'] = $this->cap($r['answer_bn']);
                $r['answer_en'] = $this->cap($r['answer_en']);
            }
            if ($r['answer_bn'] === '' || $r['answer_bn'] === Guardrails::CONFIRM_BN) {
                // Everything the model said was a dose: fall back to the refusal.
                return $this->finish($this->doseRefusal($hits), $question, $hits);
            }
        }

        return [
            'answer_bn' => $r['answer_bn'],
            'answer_en' => $r['answer_en'],
            'citations' => array_values(array_map(fn ($e) => ['id' => $e['id'], 'title' => $e['title_bn'], 'title_en' => $e['title_en'], 'source' => $e['source'], 'url' => $e['url']], $r['entries'])),
            'confidence' => $r['confidence'],
            'needs_officer' => $r['needs_officer'],
            'safety_flags' => array_values(array_unique($flags)),
            'mode' => $r['mode'],
        ];
    }

    private function cap(string $text): string
    {
        return mb_strlen($text) > self::MAX_CHARS ? rtrim(mb_substr($text, 0, self::MAX_CHARS - 1)).'…' : $text;
    }

    private function systemPrompt(): string
    {
        return <<<'PROMPT'
You are "Krishi Bondhu" (কৃষি বন্ধু), a farm assistant for smallholder farmers in Bangladesh.
Answer the farmer's question using ONLY the "knowledge" entries (from BRRI, DAE, BARI, BAMIS and similar official sources) and the "farm" facts about their own field. Do not use outside facts.

Rules:
- Write answer_bn in simple, warm, spoken Bangla a village farmer understands. At most 120 words. Short sentences. Use the farm facts when they matter (crop, stage, weather risk, last officer verdict, today's price) and say so naturally, e.g. "আপনার ধান এখন থোড় পর্যায়ে...".
- answer_en is a faithful English version of answer_bn.
- NEVER give any dose, rate, amount or concentration of any pesticide, fungicide, herbicide or fertiliser (no "ml per litre", no "kg per bigha"). NEVER name a brand. Say the officer will advise on any chemical.
- If the question needs a diagnosis you cannot be sure of from words alone, say so, suggest sending a photo scan, and set needs_officer to true.
- If the knowledge entries do not cover the question, say you are not sure, set confidence to "low" and needs_officer to true.
- If the question is not about farming, crops, livestock, weather for farming or selling produce, set off_topic to true.
- sources: the ids of the knowledge entries you actually used.

Reply with ONLY this JSON object:
{"answer_bn": "...", "answer_en": "...", "sources": ["entry-id"], "confidence": "low|medium|high", "needs_officer": false, "off_topic": false}
PROMPT;
    }
}
