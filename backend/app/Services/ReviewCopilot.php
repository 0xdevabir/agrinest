<?php

namespace App\Services;

use App\Models\Scan;

/**
 * G2 Officer Copilot: a ready-to-send verdict and message for a scan, which the officer approves
 * in one tap or edits. Built only from the BRRI/DAE steps in config/agri.php and the field's own
 * record (weather risk, crop, earlier verdicts), so it never contains a dose the AI made up.
 */
class ReviewCopilot
{
    private const VERDICT_BY_SEVERITY = ['none' => 'healthy', 'low' => 'watch', 'medium' => 'treat', 'high' => 'urgent'];

    public function draft(Scan $scan, ?string $diagnosis = null): array
    {
        $scan->loadMissing('field.activeCycle');
        $field = $scan->field;
        $label = $diagnosis ?? ($scan->ai['label'] ?? 'unknown');
        $disease = config("agri.diseases.$label") ?? config('agri.diseases.unknown');
        $severity = $disease['severity'] ?? ($scan->ai['severity'] ?? 'low');
        $verdict = self::VERDICT_BY_SEVERITY[$severity] ?? 'watch';

        // Seen before on this land and still not better: one step more urgent.
        $earlier = Scan::where('field_id', $scan->field_id)->where('id', '<', $scan->id)->where('status', 'reviewed')
            ->where('reviewed_at', '>=', now()->subDays(21))->latest('reviewed_at')->first(['verdict', 'officer_label']);
        $repeat = $earlier && $earlier->officer_label === $label && $label !== 'healthy';
        if ($repeat && $verdict === 'treat') {
            $verdict = 'urgent';
        }

        $bn = $disease['steps_bn'] ?? [];
        $en = $disease['steps_en'] ?? [];
        if (($field?->weather_risk ?? null) === 'high' && $label !== 'healthy') {
            $bn[] = 'সামনে খারাপ আবহাওয়া: বৃষ্টির আগে বা পরপরই স্প্রে করবেন না, নালা পরিষ্কার রাখুন।';
            $en[] = 'Bad weather ahead: do not spray just before or after rain, and keep drains clear.';
        }
        if ($repeat) {
            $bn[] = 'আগের সমস্যা এখনো রয়েছে। ২-৩ দিনের মধ্যে আবার ছবি পাঠান।';
            $en[] = 'The earlier problem is still there. Send new photos in 2–3 days.';
        }
        if ($label !== 'healthy') {
            $bn[] = config('agri.chemical_note.bn');
            $en[] = config('agri.chemical_note.en');
        }

        $reasons = array_values(array_filter([
            $diagnosis ? 'officer_diagnosis' : (isset($scan->ai['source']) ? 'ai_'.$scan->ai['source'] : null),
            ($field?->weather_risk ?? null) === 'high' ? 'weather_risk' : null,
            $repeat ? 'repeat_problem' : null,
            ($scan->ai['unsure'] ?? false) ? 'ai_unsure' : null,
        ]));

        return [
            'verdict' => $verdict,
            'diagnosis' => $label === 'unknown' ? null : $label,
            'title_bn' => $disease['bn'], 'title_en' => $disease['en'],
            'body_bn' => implode("\n", array_filter($bn)), 'body_en' => implode("\n", array_filter($en)),
            'reasons' => $reasons,
            'source' => 'BRRI/DAE',
        ];
    }
}
