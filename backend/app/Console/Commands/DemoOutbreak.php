<?php

namespace App\Console\Commands;

use App\Models\CropCycle;
use App\Models\Field;
use App\Models\Scan;
use App\Models\User;
use App\Services\Geo;
use App\Services\Outbreak\OutbreakDetector;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Seeds a rice blast cluster in Rangpur Sadar for the Outbreak Radar demo, then runs detection.
 * Safe to run again: it reuses its own demo farmers, fields and scans and only refreshes scan dates.
 *
 * Every account it creates is is_demo with a random password and no SMS consent, so the warnings
 * show in the app (Alerts) but no text message is ever sent to these made-up numbers.
 */
class DemoOutbreak extends Command
{
    protected $signature = 'agrinest:demo:outbreak';

    protected $description = 'Seed a demo rice blast outbreak in Rangpur and run Outbreak Radar detection';

    private const CENTER = [25.765, 89.215]; // lat, lng: paddy land west of Rangpur town

    public function handle(OutbreakDetector $detector): int
    {
        $officer = User::where('role', 'officer')->where('district', 'Rangpur')->orderByDesc('is_demo')->orderBy('id')->first()
            ?? $this->demoUser('01700000099', 'Rangpur Demo Officer', 'officer', null);

        // [phone, name, offset km east, offset km north, scan: verified | pending | null]
        $farms = [
            ['01700000090', 'Rahim Mia', 0.0, 0.0, 'verified'],
            ['01700000091', 'Karim Uddin', 0.8, 0.3, 'verified'],
            ['01700000092', 'Jamila Khatun', -0.5, 0.9, 'verified'],
            ['01700000093', 'Selim Reza', 0.3, -1.0, 'pending'],
            ['01700000094', 'Nasima Begum', 1.6, 1.1, null],   // neighbours growing rice: they get the warning
            ['01700000095', 'Abdul Kader', -1.4, -1.2, null],
        ];

        foreach ($farms as $i => [$phone, $name, $east, $north, $scan]) {
            $farmer = $this->demoUser($phone, $name, 'farmer', 'Rangpur Sadar');
            $field = $this->field($farmer, 'Demo Paddy '.($i + 1), $east, $north);
            if ($scan) {
                $this->scan($field, $farmer, $officer, $scan === 'verified', $i);
            }
        }

        $result = $detector->detect();
        $this->info('Outbreak Radar: '.json_encode($result));
        $this->line('Sign in as the Rangpur officer to see the cluster, or as a neighbour (01700000094) to see the warning.');

        return self::SUCCESS;
    }

    private function demoUser(string $phone, string $name, string $role, ?string $upazila): User
    {
        $user = User::firstWhere('phone', $phone);
        if (! $user) {
            $user = new User;
            $user->forceFill([
                'name' => $name, 'phone' => $phone, 'role' => $role, 'password' => Str::random(48),
                'district' => 'Rangpur', 'upazila' => $upazila, 'village' => 'Demo',
                'organization' => $role === 'officer' ? 'DAE Rangpur' : null, 'is_demo' => true,
            ])->save();
        }

        return $user;
    }

    private function field(User $farmer, string $name, float $east, float $north): Field
    {
        $lat = self::CENTER[0] + $north / 110.574;
        $lng = self::CENTER[1] + $east / (111.320 * cos(deg2rad(self::CENTER[0])));
        $s = 0.0018; // ~200 m plot
        $polygon = Geo::polygon([[$lng, $lat + $s], [$lng + $s, $lat + $s], [$lng + $s, $lat], [$lng, $lat]]);
        $ring = array_slice($polygon['coordinates'][0], 0, -1);
        [$cLat, $cLng] = Geo::center($ring);

        $field = Field::firstOrCreate(['farmer_id' => $farmer->id, 'name' => $name], [
            'created_by' => $farmer->id, 'boundary' => $polygon, 'lat' => $cLat, 'lng' => $cLng,
            'area_acres' => Geo::acres($ring), 'district' => 'Rangpur', 'upazila' => 'Rangpur Sadar', 'village' => 'Demo',
        ]);
        if (! $field->cycles()->where('status', 'active')->exists()) {
            CropCycle::create([
                'field_id' => $field->id, 'crop' => 'rice', 'variety' => 'BRRI dhan28',
                'sown_on' => today()->subDays(55), 'expected_harvest_on' => today()->subDays(55)->addDays((int) config('agri.crops.rice.days', 120)),
            ]);
        }
        if (! $field->weather) {
            // Blast weather (BRRI): humid nights near 20–24 °C with drizzle. Labelled as cached demo data.
            $field->forceFill(['weather' => [
                'place' => 'Rangpur', 'source' => 'demo', 'cached' => true,
                'current' => ['temp_c' => 27, 'humidity' => 92, 'condition' => 'Cloudy'],
                'daily' => array_map(fn ($d) => [
                    'day' => today()->addDays($d)->toDateString(), 'condition' => 'Drizzle', 'high_c' => 29 - ($d % 2),
                    'humidity' => 93, 'rain_chance' => 60, 'wind_kph' => 8, 'icon' => 'rain',
                ], range(0, 4)),
            ]])->saveQuietly();
        }

        return $field;
    }

    private function scan(Field $field, User $farmer, User $officer, bool $verified, int $i): void
    {
        $d = config('agri.diseases.rice_blast');
        $scan = Scan::where('field_id', $field->id)->where('ai->source', 'demo-outbreak')->first();
        if (! $scan) {
            $scan = Scan::create([
                'field_id' => $field->id,
                'crop_cycle_id' => $field->cycles()->where('status', 'active')->value('id'),
                'submitted_by' => $farmer->id,
                'ai' => [
                    'label' => 'rice_blast', 'name_en' => $d['en'], 'name_bn' => $d['bn'], 'confidence' => 0.85, 'severity' => 'high',
                    'summary_en' => 'Demo data: seeded example, not a real analysis.', 'summary_bn' => 'ডেমো তথ্য: নমুনা, প্রকৃত বিশ্লেষণ নয়।',
                    'steps_en' => $d['steps_en'], 'steps_bn' => $d['steps_bn'], 'source' => 'demo-outbreak',
                    'chemical_note_en' => config('agri.chemical_note.en'), 'chemical_note_bn' => config('agri.chemical_note.bn'),
                ],
                'status' => $verified ? 'reviewed' : 'pending',
                'reviewed_by' => $verified ? $officer->id : null,
                'reviewed_at' => $verified ? now() : null,
                'verdict' => $verified ? 'treat' : null,
            ]);
        }
        // Keep the cluster inside the detection window on every run.
        $scan->forceFill(['created_at' => now()->subDays(1 + $i)])->saveQuietly();
        $field->forceFill(['health_status' => $verified ? 'treat' : 'urgent', 'health_score' => $verified ? 40 : 20, 'last_scan_at' => $scan->created_at])->saveQuietly();
    }
}
