<?php

namespace App\Console\Commands;

use App\Jobs\NotifyDisasterArea;
use App\Models\CropCycle;
use App\Models\DamageReport;
use App\Models\DisasterEvent;
use App\Models\Field;
use App\Models\User;
use App\Services\Disaster\LossEstimator;
use App\Services\Geo;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Demo world for Disaster Shield: a Sylhet/Sunamganj flash flood that also reaches Mymensingh, so the
 * demo officer (Mymensingh) has a report to verify and the demo farmer Abir sees the banner and files
 * his own report live. Everything created is flagged demo. Safe to run again: nothing is duplicated,
 * and a re-run only refreshes the event's dates so it stays active.
 */
class DemoFlood extends Command
{
    protected $signature = 'agrinest:demo:flood {--notify : Also send the in-app/SMS notices (SmsNotifier, consent checked)}';

    protected $description = 'Declare the demo Sylhet/Sunamganj flash flood with demo damage reports';

    /** Demo farmers outside the seeded world: [phone, name, district, upazila, village, [lng, lat], crop, damage, pct, verdict] */
    private const FARMERS = [
        ['01700000090', 'Jamal Uddin', 'Sunamganj', 'Tahirpur', 'Matian Haor', [91.1720, 25.0850], 'rice', 'submerged', 90, 'approve'],
        ['01700000091', 'Kulsum Begum', 'Sunamganj', 'Tahirpur', 'Badaghat', [91.1950, 25.1010], 'rice', 'submerged', 80, 'adjust'],
        ['01700000092', 'Harun Mia', 'Sunamganj', 'Derai', 'Kulanj', [91.3480, 24.8010], 'rice', 'washed_away', 100, 'approve'],
        ['01700000093', 'Rina Akter', 'Sunamganj', 'Sunamganj Sadar', 'Gourarang', [91.3990, 25.0660], 'potato', 'sand_cast', 60, null],
        ['01700000094', 'Babul Hossain', 'Sylhet', 'Companiganj', 'Islampur', [91.7520, 25.0710], 'rice', 'submerged', 70, 'approve'],
        ['01700000095', 'Shefali Rani', 'Sylhet', 'Gowainghat', 'Rustampur', [91.9810, 25.1020], 'rice', 'lodging', 40, null],
        ['01700000096', 'Motin Sheikh', 'Sylhet', 'Gowainghat', 'Jaflong', [92.0120, 25.1640], 'maize', 'washed_away', 85, 'reject'],
    ];

    /** Officers for districts the seeded world has none in, so every demo report has someone to verify it. */
    private const OFFICERS = [
        ['01700000089', 'Mahbub Alam', 'Sunamganj'],
    ];

    public function handle(LossEstimator $estimator): int
    {
        $admin = User::where('role', 'admin')->orderBy('id')->first();

        $event = DisasterEvent::where('source', 'demo')->where('is_demo', true)->first();
        $fresh = ! $event;
        $event ??= new DisasterEvent(['source' => 'demo', 'is_demo' => true]);
        $event->fill([
            'type' => 'flash_flood',
            'name' => 'সিলেট-সুনামগঞ্জ আকস্মিক বন্যা (Sylhet–Sunamganj flash flood)',
            'districts' => ['Sylhet', 'Sunamganj', 'Mymensingh'],
            'upazilas' => [],
            'starts_on' => today()->subDays(3),
            'ends_on' => today()->addDays(7),
            'status' => 'active',
            'declared_by' => $event->declared_by ?? $admin?->id,
            'note' => 'Demo data: upstream rain from Meghalaya flooded the haors. Not a real event.',
            'signal' => ['demo' => true, 'alerts' => ['heavy_rain' => 12]],
        ]);
        $event->forceFill(['is_demo' => true, 'source' => 'demo'])->save();
        $this->info(($fresh ? 'Declared' : 'Refreshed')." demo event #{$event->id}.");

        $officers = [];
        foreach (self::OFFICERS as [$phone, $name, $district]) {
            $officers[$district] = $this->demoUser($phone, ['name' => $name, 'role' => 'officer', 'district' => $district, 'organization' => "DAE $district"]);
        }
        foreach (User::where('role', 'officer')->where('is_demo', true)->orderBy('id')->get() as $o) {
            $officers[$o->district] ??= $o;
        }

        $made = 0;
        foreach (self::FARMERS as [$phone, $name, $district, $upazila, $village, $at, $crop, $damage, $pct, $verdict]) {
            $farmer = $this->demoUser($phone, ['name' => $name, 'role' => 'farmer', 'district' => $district, 'upazila' => $upazila, 'village' => $village]);
            $field = $this->demoField($farmer, "$village Plot", $at, $crop);
            $made += (int) $this->report($estimator, $event, $field, $farmer, $crop, $damage, $pct, $verdict, $officers[$district] ?? null);
        }

        // In the seeded Mymensingh world: Rahim's paddy reported by agent Karim, waiting for officer Nasrin.
        // Abir is left without a report so he can file one live in the demo.
        $karim = User::where('phone', '01700000002')->first();
        $rahim = User::where('phone', '01700000005')->first();
        $rahimField = $rahim ? Field::where('farmer_id', $rahim->id)->with('activeCycle')->orderBy('id')->first() : null;
        if ($rahimField) {
            $made += (int) $this->report($estimator, $event, $rahimField, $karim ?? $rahim, $rahimField->activeCycle?->crop ?? 'rice', 'submerged', 55, null, null);
        }

        if ($this->option('notify')) {
            NotifyDisasterArea::dispatch($event->id);
            $this->line('Notices queued (consent is checked per farmer).');
        }
        $this->info("$made new demo report(s). Demo officer logins see their district's queue under Disaster Shield.");

        return self::SUCCESS;
    }

    private function demoUser(string $phone, array $attrs): User
    {
        $user = User::firstOrCreate(['phone' => $phone], $attrs + ['password' => Str::random(40)]);
        if (! $user->is_demo) {
            DB::table('users')->where('id', $user->id)->update(['is_demo' => true]);
            $user->is_demo = true;
        }

        return $user;
    }

    /** A ~1.5 acre square around the point, with an active crop. */
    private function demoField(User $farmer, string $name, array $at, string $crop): Field
    {
        $field = Field::where('farmer_id', $farmer->id)->where('name', $name)->first();
        if (! $field) {
            [$lng, $lat] = $at;
            $d = 0.0004;
            $ring = [[$lng - $d, $lat - $d], [$lng + $d, $lat - $d], [$lng + $d, $lat + $d], [$lng - $d, $lat + $d]];
            $field = Field::create([
                'farmer_id' => $farmer->id, 'created_by' => $farmer->id, 'name' => $name, 'boundary' => Geo::polygon($ring),
                'lat' => $lat, 'lng' => $lng, 'area_acres' => round(Geo::acres($ring), 3),
                'district' => $farmer->district, 'upazila' => $farmer->upazila, 'village' => $farmer->village,
            ]);
        }
        if (! $field->activeCycle()->exists()) {
            CropCycle::create([
                'field_id' => $field->id, 'crop' => $crop, 'status' => 'active',
                'sown_on' => today()->subDays(70), 'expected_harvest_on' => today()->subDays(70)->addDays((int) config("agri.crops.$crop.days", 120)),
            ]);
        }

        return $field->load('activeCycle');
    }

    private function report(LossEstimator $estimator, DisasterEvent $event, Field $field, User $by, string $crop, string $damage, int $pct, ?string $verdict, ?User $officer): bool
    {
        if (DamageReport::where('disaster_event_id', $event->id)->where('field_id', $field->id)->exists()) {
            return false;
        }
        $cycle = $field->activeCycle;
        $report = DamageReport::create($estimator->estimate($field, $cycle, $cycle?->crop ?? $crop, $pct) + [
            'disaster_event_id' => $event->id,
            'field_id' => $field->id,
            'crop_cycle_id' => $cycle?->id,
            'farmer_id' => $field->farmer_id,
            'submitted_by' => $by->id,
            'damage_type' => $damage,
            'loss_pct' => $pct,
            'note' => 'ডেমো তথ্য (demo data)',
            'photos' => [],
            'district' => $field->district,
            'upazila' => $field->upazila,
            'is_demo' => true,
        ]);

        if ($verdict && $officer && $officer->district === $report->district) {
            $verifiedPct = $verdict === 'adjust' ? max(0, $pct - 20) : $pct;
            $loss = $verdict === 'reject' ? null : $estimator->loss($report->expected_kg, $report->price_per_kg, $verifiedPct);
            $report->forceFill([
                'status' => ['approve' => 'approved', 'adjust' => 'adjusted', 'reject' => 'rejected'][$verdict],
                'verified_loss_pct' => $loss ? $verifiedPct : null,
                'verified_loss_kg' => $loss['loss_kg'] ?? null,
                'verified_loss_bdt' => $loss['loss_bdt'] ?? null,
                'reviewed_by' => $officer->id,
                'reviewed_at' => now(),
                'review_note' => match ($verdict) {
                    'adjust' => 'মাঠ পরিদর্শনে আংশিক ক্ষতি পাওয়া গেছে (demo)',
                    'reject' => 'ক্ষতি দুর্যোগের কারণে নয় (demo)',
                    default => null,
                },
            ])->save();
        }

        return true;
    }
}
