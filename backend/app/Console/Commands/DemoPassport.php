<?php

namespace App\Console\Commands;

use App\Models\CropCycle;
use App\Models\Field;
use App\Models\Guidance;
use App\Models\Listing;
use App\Models\Offer;
use App\Models\Scan;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Gives a demo farmer a two-season history (Aman + Rabi) so the Krishi Passport has something
 * real to show: harvested cycles with yields, officer-reviewed scans, guidance done on time,
 * and completed market deals. Idempotent: every row is keyed, so running it again changes nothing.
 * Only touches accounts flagged users.is_demo.
 */
class DemoPassport extends Command
{
    protected $signature = 'agrinest:demo:passport {--phone= : Demo farmer phone (default: first demo farmer)}';

    protected $description = 'Seed a rich two-season history for a demo farmer so the Krishi Passport looks complete';

    private const MARK = 'passport-demo:';

    public function handle(): int
    {
        $farmer = User::query()->where('is_demo', true)->where('role', 'farmer')
            ->when($this->option('phone'), fn ($q, $p) => $q->where('phone', $p))
            ->orderBy('id')->first();
        if (! $farmer) {
            $this->error('No demo farmer found (users.is_demo). Run `php artisan db:seed` first.');

            return self::FAILURE;
        }
        $fields = Field::query()->where('farmer_id', $farmer->id)->orderBy('id')->get();
        if ($fields->isEmpty()) {
            $this->error("Demo farmer {$farmer->name} has no fields. Run `php artisan db:seed` first.");

            return self::FAILURE;
        }
        $officer = User::query()->where('role', 'officer')->where('district', $farmer->district)->orderByDesc('is_demo')->orderBy('id')->first();
        $buyer = User::query()->where('role', 'buyer')->where('is_demo', true)->orderBy('id')->first();
        if (! $officer || ! $buyer) {
            $this->error('A demo officer in the farmer\'s district and a demo buyer are needed. Run `php artisan db:seed` first.');

            return self::FAILURE;
        }

        // Fixed to the calendar, so re-runs in the same year find the same rows.
        $y = (int) now()->year - 1;
        $aman = Carbon::create($y, 7, 12);
        $rabi = Carbon::create($y, 11, 20);

        // [field index, crop, variety, sown, days, yield ratio vs plan, scan verdict, guidance days]
        $plan = [
            [0, 'rice', 'BRRI dhan49', $aman, 125, 1.04, 'watch', 2],
            [1, 'rice', 'BRRI dhan75', $aman->copy()->addDays(6), 120, 0.97, 'healthy', null],
            [2, 'jute', 'O-9897', $aman->copy()->subDays(95), 115, 0.92, 'healthy', null],
            [0, 'wheat', 'BARI Gom-33', $rabi->copy()->addDays(8), 110, 1.01, 'healthy', null],
            [1, 'potato', 'BARI Alu-7 (Diamant)', $rabi, 92, 1.08, 'treat', 3],
            [2, 'mustard', 'BARI Sarisha-14', $rabi->copy()->subDays(10), 85, 0.95, 'healthy', null],
            [3, 'tomato', 'BARI Tomato-15', $rabi->copy()->subDays(40), 100, 0.9, 'treat', 4],
        ];

        $made = 0;
        DB::transaction(function () use ($plan, $fields, $farmer, $officer, $buyer, $y, &$made) {
            foreach ($plan as $i => [$idx, $crop, $variety, $sown, $days, $ratio, $verdict, $guidanceDays]) {
                $field = $fields[$idx % $fields->count()];
                $harvested = $sown->copy()->addDays($days);
                $estimate = config("agri.crops.$crop.t_per_ha") * 1000 * ($field->area_acres / 2.47105);

                $cycle = $this->cycle($field, $crop, $sown, [
                    'variety' => $variety, 'expected_harvest_on' => $harvested->toDateString(), 'status' => 'harvested',
                    'harvested_on' => $harvested->toDateString(), 'actual_yield_kg' => round($estimate * $ratio),
                ]);
                $made += (int) $cycle->wasRecentlyCreated;

                $scanAt = $sown->copy()->addDays((int) round($days * 0.45))->setTime(10, 30);
                $scan = $this->scan($field, $cycle, $farmer, $officer, $verdict, $scanAt, "$i");
                if ($guidanceDays !== null) {
                    $g = Guidance::query()->firstOrCreate(['scan_id' => $scan->id], [
                        'field_id' => $field->id, 'officer_id' => $officer->id, 'priority' => $verdict === 'treat' ? 'urgent' : 'normal',
                        'title' => $verdict === 'treat' ? 'আক্রান্ত পাতা সরান, ৫ দিন পর আবার ছবি দিন' : 'পানি নিয়ন্ত্রণ রাখুন, নজরে রাখুন',
                        'body' => 'রাসায়নিক ব্যবহারের আগে স্থানীয় কৃষি কর্মকর্তার সাথে নিশ্চিত করুন (BRRI/DAE নির্দেশনা)।',
                        'due_on' => $scanAt->copy()->addDays(5)->toDateString(),
                        'done_at' => $scanAt->copy()->addDays($guidanceDays),
                    ]);
                    DB::table('guidance')->where('id', $g->id)->update(['created_at' => $scanAt->copy()->addHours(6), 'updated_at' => $scanAt->copy()->addDays($guidanceDays)]);
                }

                // Most harvests were sold on the AgriNest market; tomato was withdrawn (sold locally).
                $qty = (int) round($cycle->actual_yield_kg * 0.7);
                $price = (float) config("agri.crops.$crop.price");
                $listing = Listing::query()->firstOrCreate(['farmer_id' => $farmer->id, 'note' => self::MARK."listing-$i"], [
                    'field_id' => $field->id, 'crop' => $crop, 'quantity_kg' => $qty, 'price_per_kg' => $price,
                    'district' => $farmer->district, 'status' => $crop === 'tomato' ? 'closed' : 'sold',
                ]);
                DB::table('listings')->where('id', $listing->id)->update(['created_at' => $harvested->copy()->addDay(), 'updated_at' => $harvested->copy()->addDays(4)]);
                if ($crop !== 'tomato') {
                    $offer = Offer::query()->firstOrCreate(['listing_id' => $listing->id], [
                        'buyer_id' => $buyer->id, 'farmer_id' => $farmer->id, 'turn_user_id' => $farmer->id,
                        'quantity_kg' => $qty, 'price_per_kg' => round($price * 0.97, 2), 'status' => 'accepted',
                    ]);
                    DB::table('offers')->where('id', $offer->id)->update(['created_at' => $harvested->copy()->addDays(2), 'updated_at' => $harvested->copy()->addDays(4)]);
                }
            }

            // Other farmers' harvests in the district give rice a local (district) yield baseline.
            $neighbour = User::query()->where('is_demo', true)->where('role', 'farmer')->where('district', $farmer->district)->where('id', '!=', $farmer->id)->orderBy('id')->first();
            $plot = $neighbour ? Field::query()->where('farmer_id', $neighbour->id)->orderBy('id')->first() : null;
            if ($plot) {
                foreach ([[$y - 2, 0.93], [$y - 1, 1.0], [$y, 0.96]] as [$year, $r]) {
                    $sown = Carbon::create($year, 7, 20);
                    $this->cycle($plot, 'rice', $sown, [
                        'variety' => 'BRRI dhan49', 'expected_harvest_on' => $sown->copy()->addDays(125)->toDateString(), 'status' => 'harvested',
                        'harvested_on' => $sown->copy()->addDays(125)->toDateString(), 'actual_yield_kg' => round(3200 * ($plot->area_acres / 2.47105) * $r),
                    ]);
                }
            }
        });

        $this->info("Krishi Passport demo ready for {$farmer->name} ({$farmer->district}). New harvest records: $made.");
        $this->line('Sign in as the demo farmer, open Profile → কৃষি পাসপোর্ট, and create a share link.');

        return self::SUCCESS;
    }

    /** whereDate, not a plain where: SQLite keeps the cast date with a time part. */
    private function cycle(Field $field, string $crop, Carbon $sown, array $values): CropCycle
    {
        return CropCycle::query()->where('field_id', $field->id)->where('crop', $crop)->whereDate('sown_on', $sown->toDateString())->first()
            ?? CropCycle::create(['field_id' => $field->id, 'crop' => $crop, 'sown_on' => $sown->toDateString()] + $values);
    }

    private function scan(Field $field, CropCycle $cycle, User $farmer, User $officer, string $verdict, Carbon $at, string $key): Scan
    {
        $label = ['healthy' => 'healthy', 'watch' => 'leaf_yellowing', 'treat' => 'brown_spot'][$verdict];
        $d = config("agri.diseases.$label");
        $severity = ['healthy' => 'none', 'watch' => 'low', 'treat' => 'medium'][$verdict];
        $scan = Scan::query()->firstOrCreate(['field_id' => $field->id, 'note' => self::MARK."scan-$key"], [
            'crop_cycle_id' => $cycle->id,
            'submitted_by' => $farmer->id,
            'ai' => [
                'label' => $label, 'name_en' => $d['en'], 'name_bn' => $d['bn'], 'confidence' => 0.8, 'severity' => $severity,
                'summary_en' => 'Demo data: seeded example, not a real analysis.', 'summary_bn' => 'ডেমো তথ্য: নমুনা, প্রকৃত বিশ্লেষণ নয়।',
                'steps_en' => $d['steps_en'], 'steps_bn' => $d['steps_bn'], 'source' => 'demo-seed',
                'chemical_note_en' => config('agri.chemical_note.en'), 'chemical_note_bn' => config('agri.chemical_note.bn'),
            ],
            'status' => 'reviewed',
            'reviewed_by' => $officer->id,
            'reviewed_at' => $at->copy()->addHours(5),
            'verdict' => $verdict,
        ]);
        DB::table('scans')->where('id', $scan->id)->update(['created_at' => $at, 'updated_at' => $at->copy()->addHours(5)]);

        return $scan->refresh();
    }
}
