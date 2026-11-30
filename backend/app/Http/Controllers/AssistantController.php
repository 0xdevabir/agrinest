<?php

namespace App\Http\Controllers;

use App\Models\AssistantMessage;
use App\Models\Field;
use App\Models\OfficerQuestion;
use App\Services\Assistant\FarmContext;
use App\Services\Assistant\KrishiBondhu;
use App\Services\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Krishi Bondhu (কৃষি বন্ধু): a farmer (or their agent) asks in Bangla, gets a short answer grounded in
 * BRRI/DAE/BARI/BAMIS entries and personalised with their own field, and can send it to the officer.
 */
class AssistantController extends Controller
{
    public function __construct(private Audit $audit) {}

    public function ask(Request $request, FarmContext $context, KrishiBondhu $bondhu): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->isRole('farmer', 'agent'), 403, __('assistant.farmers_only'));
        $data = $request->validate([
            'question' => ['required', 'string', 'min:2', 'max:500'],
            'field_id' => ['nullable', 'integer'],
            'lang' => ['nullable', 'in:bn,en'],
        ]);

        $field = $context->field($user, $data['field_id'] ?? null);
        $facts = $context->build($user, $field);
        $answer = $bondhu->answer(trim($data['question']), $facts);

        $message = AssistantMessage::create([
            'user_id' => $user->id,
            'field_id' => $field?->id,
            'question' => trim($data['question']),
            'answer_bn' => $answer['answer_bn'],
            'answer_en' => $answer['answer_en'],
            'citations' => $answer['citations'],
            'confidence' => $answer['confidence'],
            'needs_officer' => $answer['needs_officer'],
            'safety_flags' => $answer['safety_flags'],
            'mode' => $answer['mode'],
            'lang' => $data['lang'] ?? 'bn',
            'context' => $context->chips($facts),
        ]);
        $this->audit->record('assistant.asked', $message, [
            'mode' => $answer['mode'], 'confidence' => $answer['confidence'], 'flags' => $answer['safety_flags'], 'field_id' => $field?->id,
        ], ['label' => 'assistant:'.$message->id, 'district' => $field?->district ?? $user->district]);

        return response()->json(['message' => $this->present($message)]);
    }

    public function history(Request $request): JsonResponse
    {
        $messages = AssistantMessage::where('user_id', $request->user()->id)
            ->with(['officerQuestion.officer:id,name'])
            ->latest('id')->limit(30)->get()->reverse()->values();

        return response()->json(['messages' => $messages->map(fn ($m) => $this->present($m))]);
    }

    public function escalate(Request $request, AssistantMessage $message): JsonResponse
    {
        $user = $request->user();
        abort_unless($message->user_id === $user->id, 404, __('assistant.not_yours'));

        $existing = $message->officerQuestion()->first();
        if ($existing) {
            return response()->json(['message' => $this->present($message->load('officerQuestion.officer:id,name')), 'notice' => __('assistant.escalated')]);
        }

        $field = $message->field_id ? Field::visibleTo($user)->find($message->field_id) : null;
        if ($user->isRole('agent') && ! $field) {
            abort(422, __('assistant.needs_field'));
        }
        $farmerId = $field?->farmer_id ?? $user->id;
        $district = $field?->district ?? $user->district;

        $question = OfficerQuestion::create([
            'farmer_id' => $farmerId,
            'asked_by' => $user->id,
            'field_id' => $field?->id,
            'assistant_message_id' => $message->id,
            'district' => $district,
            'question' => $message->question,
            'ai_answer' => $message->answer_bn,
            'status' => 'open',
        ]);
        $this->audit->record('assistant.escalated', $question, ['assistant_message_id' => $message->id], ['label' => 'officer_question:'.$question->id, 'district' => $district]);

        return response()->json(['message' => $this->present($message->load('officerQuestion.officer:id,name')), 'notice' => __('assistant.escalated')]);
    }

    /** The answer as the app shows it, with the "cached" label when Nova was unavailable. */
    public static function present(AssistantMessage $m): array
    {
        $q = $m->relationLoaded('officerQuestion') ? $m->officerQuestion : null;

        return [
            'id' => $m->id,
            'question' => $m->question,
            'answer_bn' => $m->answer_bn,
            'answer_en' => $m->answer_en,
            'citations' => $m->citations ?? [],
            'confidence' => $m->confidence,
            'needs_officer' => $m->needs_officer,
            'safety_flags' => $m->safety_flags ?? [],
            'mode' => $m->mode,
            'cached' => $m->mode === 'cached',
            'cached_label' => $m->mode === 'cached' ? ['bn' => trans('assistant.cached_label', [], 'bn'), 'en' => trans('assistant.cached_label', [], 'en')] : null,
            'context' => $m->context ?? [],
            'field_id' => $m->field_id,
            'created_at' => $m->created_at?->toIso8601String(),
            'officer_question' => $q ? [
                'id' => $q->id,
                'status' => $q->status,
                'answer' => $q->answer,
                'answered_at' => $q->answered_at?->toIso8601String(),
                'officer' => $q->officer?->name,
            ] : null,
        ];
    }
}
