<?php

namespace App\Http\Controllers;

use App\Models\OfficerQuestion;
use App\Services\Audit;
use App\Services\Sms\SmsNotifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Questions farmers sent from Krishi Bondhu to their district's officer. An officer sees and answers
 * only their own district; the farmer is told by SMS (if they consented) and in the app.
 * Phone numbers are never listed here.
 */
class OfficerQuestionController extends Controller
{
    public function __construct(private Audit $audit) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->isRole('officer'), 403, __('assistant.officers_only'));
        $status = $request->query('status');

        $questions = OfficerQuestion::query()->forOfficer($user)
            ->when(in_array($status, ['open', 'answered'], true), fn ($q) => $q->where('status', $status))
            ->with(['farmer:id,name,upazila', 'field:id,name', 'officer:id,name', 'message:id,citations,confidence,safety_flags,mode,context'])
            ->orderByRaw("CASE WHEN status = 'open' THEN 0 ELSE 1 END")->latest('id')
            ->limit(50)->get();

        return response()->json([
            'questions' => $questions->map(fn (OfficerQuestion $q) => $this->present($q)),
            'open' => OfficerQuestion::query()->forOfficer($user)->where('status', 'open')->count(),
        ]);
    }

    public function answer(Request $request, OfficerQuestion $question, SmsNotifier $sms): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->isRole('officer'), 403, __('assistant.officers_only'));
        abort_unless(OfficerQuestion::query()->forOfficer($user)->whereKey($question->id)->exists(), 403, __('assistant.other_district'));
        $data = $request->validate(['answer' => ['required', 'string', 'min:2', 'max:2000']]);

        $updated = DB::transaction(function () use ($question, $user, $data) {
            // Lock so two officers answering at once cannot both win.
            $locked = OfficerQuestion::whereKey($question->id)->lockForUpdate()->first();
            if ($locked->status !== 'open') {
                return null;
            }
            $locked->update(['status' => 'answered', 'answer' => trim($data['answer']), 'answered_by' => $user->id, 'answered_at' => now()]);
            $this->audit->record('officer_question.answered', $locked, ['status' => ['open', 'answered']], ['label' => 'officer_question:'.$locked->id, 'district' => $locked->district]);

            return $locked;
        });
        abort_if($updated === null, 409, __('assistant.already_answered'));

        // SMS only with consent; the SMS log row also shows in the farmer's in-app alerts.
        $sms->notify($updated->farmer, 'assistant_answer');

        return response()->json([
            'question' => $this->present($updated->load(['farmer:id,name,upazila', 'field:id,name', 'officer:id,name', 'message:id,citations,confidence,safety_flags,mode,context'])),
            'notice' => __('assistant.answered'),
        ]);
    }

    private function present(OfficerQuestion $q): array
    {
        return [
            'id' => $q->id,
            'question' => $q->question,
            'ai_answer' => $q->ai_answer,
            'status' => $q->status,
            'answer' => $q->answer,
            'answered_at' => $q->answered_at?->toIso8601String(),
            'officer' => $q->officer?->name,
            'farmer' => $q->farmer ? ['name' => $q->farmer->name, 'upazila' => $q->farmer->upazila] : null,
            'field' => $q->field ? ['id' => $q->field->id, 'name' => $q->field->name] : null,
            'district' => $q->district,
            'citations' => $q->message?->citations ?? [],
            'confidence' => $q->message?->confidence,
            'safety_flags' => $q->message?->safety_flags ?? [],
            'context' => $q->message?->context ?? [],
            'created_at' => $q->created_at?->toIso8601String(),
        ];
    }
}
