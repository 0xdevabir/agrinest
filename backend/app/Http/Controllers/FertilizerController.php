<?php

namespace App\Http\Controllers;

use App\Models\Field;
use App\Services\Fertilizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** F1: how much urea, TSP, potash… a piece of land needs, from a cited BRRI/BARC recommendation. */
class FertilizerController extends Controller
{
    public function plan(Request $request, Fertilizer $fertilizer): JsonResponse
    {
        $data = $request->validate([
            'field_id' => 'nullable|integer|required_without:acres',
            'acres' => 'nullable|numeric|min:0.001|max:2000|required_without:field_id',
            'crop' => ['nullable', Rule::in(array_keys(config('agri.crops')))],
            'season' => 'nullable|string|max:20',
        ]);

        $field = null;
        if (isset($data['field_id'])) {
            $field = Field::with('activeCycle')->find($data['field_id']);
            abort_unless($field && $field->isVisibleTo($request->user()), 404);
        }
        $crop = $data['crop'] ?? $field?->activeCycle?->crop;
        $acres = (float) ($data['acres'] ?? $field->area_acres);

        $plan = $crop ? $fertilizer->plan($crop, $data['season'] ?? null, $acres) : null;

        return response()->json([
            'plan' => $plan,
            'field' => $field ? ['id' => $field->id, 'name' => $field->name, 'acres' => (float) $field->area_acres] : null,
            'crop' => $crop,
            'supported' => $fertilizer->supported(),
            // Always shown: the calculator is a guide, not a prescription.
            'note_bn' => 'এটি BRRI/BARC সুপারিশের সাধারণ মাত্রা (মাঝারি উর্বর মাটি)। মাটি পরীক্ষা করালে ও আপনার উপসহকারী কৃষি কর্মকর্তার (SAAO) সাথে মিলিয়ে নিলে আরও সঠিক হবে।',
            'note_en' => 'General BRRI/BARC dose for medium-fertility soil. A soil test and a check with your SAAO make it more accurate.',
        ]);
    }
}
