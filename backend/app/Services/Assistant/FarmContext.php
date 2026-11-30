<?php

namespace App\Services\Assistant;

use App\Models\Field;
use App\Models\Scan;
use App\Models\User;
use App\Services\Agronomy;
use App\Services\Prices\PriceInsights;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The asker's own farm, in a few facts the model can use: crop, stage, weather risk, the last
 * officer verdict and today's price. Only fields visible to the asker are ever read, and no names,
 * phone numbers or locations finer than the district go to the model.
 */
class FarmContext
{
    public function __construct(private Agronomy $agronomy, private PriceInsights $prices) {}

    /** The field the question is about: the one asked for, else the asker's first growing field. */
    public function field(User $user, ?int $fieldId): ?Field
    {
        $query = Field::query()->visibleTo($user)->with('activeCycle');
        if ($fieldId) {
            return $query->whereKey($fieldId)->first() ?? abort(404, __('assistant.field_not_found'));
        }

        return $user->isRole('farmer')
            ? $query->orderByRaw('CASE WHEN EXISTS (SELECT 1 FROM crop_cycles c WHERE c.field_id = fields.id AND c.status = ?) THEN 0 ELSE 1 END', ['active'])->orderBy('id')->first()
            : null;
    }

    /** @return array<string, mixed> facts for the prompt and the "personalised for" chips */
    public function build(User $user, ?Field $field): array
    {
        $facts = ['district' => $field?->district ?? $user->district, 'month' => now()->format('F')];
        if (! $field) {
            return $facts;
        }
        $facts['field'] = $field->name;
        $facts['area_acres'] = $field->area_acres;

        $cycle = $field->activeCycle;
        if ($cycle) {
            $crop = config("agri.crops.{$cycle->crop}");
            $facts['crop'] = ['id' => $cycle->crop, 'bn' => $crop['bn'] ?? $cycle->crop, 'en' => $crop['en'] ?? $cycle->crop];
            $facts['variety'] = $cycle->variety;
            $this->safely(function () use (&$facts, $cycle) {
                $p = $this->agronomy->progress($cycle);
                $facts['stage'] = ['bn' => $p['stage']['bn'], 'en' => $p['stage']['en'], 'day' => $p['day'], 'harvest_in_days' => $p['harvest_in_days']];
            });
        }

        $this->safely(function () use (&$facts, $field) {
            $weather = $this->agronomy->assessWeather($field->weather);
            $facts['weather'] = ['risk' => $weather['risk'], 'alerts_bn' => array_column($weather['alerts'], 'bn'), 'alerts_en' => array_column($weather['alerts'], 'en')];
        });

        $verdict = Scan::where('field_id', $field->id)->where('status', 'reviewed')->latest('reviewed_at')->with('guidance:id,scan_id,title')->first();
        if ($verdict) {
            $facts['last_verdict'] = [
                'verdict' => $verdict->verdict,
                'bn' => trans("sms.verdicts.{$verdict->verdict}", [], 'bn'),
                'disease' => $verdict->ai['name_en'] ?? null,
                'disease_bn' => $verdict->ai['name_bn'] ?? null,
                'advice_title' => $verdict->guidance?->title,
                'date' => $verdict->reviewed_at?->toDateString(),
            ];
        }

        if ($cycle && in_array($cycle->crop, $this->prices->commodities(), true)) {
            $this->safely(function () use (&$facts, $cycle, $field) {
                $s = $this->prices->summary($cycle->crop, $field->district);
                if ($s['latest'] ?? null) {
                    $facts['price'] = ['per_kg' => $s['latest']['price_per_kg'], 'scope' => $s['scope'], 'hint_bn' => $s['hint']['bn'] ?? null, 'hint_en' => $s['hint']['en'] ?? null, 'cached' => $s['cached'] ?? false];
                }
            });
        }

        return $facts;
    }

    /** Short labels the app shows under an answer: what it was personalised with. */
    public function chips(array $facts): array
    {
        $chips = [];
        if (isset($facts['crop'])) {
            $chips[] = ['bn' => $facts['crop']['bn'].(isset($facts['stage']) ? ' · '.$facts['stage']['bn'] : ''), 'en' => $facts['crop']['en'].(isset($facts['stage']) ? ' · '.$facts['stage']['en'] : '')];
        }
        if (($facts['weather']['risk'] ?? 'none') !== 'none') {
            $risk = ['low' => ['কম', 'low'], 'medium' => ['মাঝারি', 'medium'], 'high' => ['বেশি', 'high']][$facts['weather']['risk']];
            $chips[] = ['bn' => "আবহাওয়া ঝুঁকি: {$risk[0]}", 'en' => "Weather risk: {$risk[1]}"];
        }
        if (isset($facts['last_verdict'])) {
            $chips[] = ['bn' => 'অফিসারের রায়: '.$facts['last_verdict']['bn'], 'en' => 'Officer verdict: '.$facts['last_verdict']['verdict']];
        }
        if (isset($facts['price'])) {
            $chips[] = ['bn' => 'দাম: ৳'.$facts['price']['per_kg'].'/কেজি', 'en' => 'Price: Tk '.$facts['price']['per_kg'].'/kg'];
        }

        return $chips;
    }

    private function safely(callable $fn): void
    {
        try {
            $fn();
        } catch (Throwable $e) {
            Log::info('assistant.context partial', ['error' => $e->getMessage()]);
        }
    }
}
