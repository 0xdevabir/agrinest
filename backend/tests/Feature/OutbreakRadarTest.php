<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\CropCycle;
use App\Models\Field;
use App\Models\Outbreak;
use App\Models\OutbreakAlert;
use App\Models\Scan;
use App\Models\SmsLog;
use App\Models\User;
use App\Services\Outbreak\DiseaseWeather;
use App\Services\Outbreak\OutbreakDetector;
use App\Services\Outbreak\SpaceTimeClusterer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OutbreakRadarTest extends TestCase
{
    use RefreshDatabase;

    private const LAT = 25.765;

    private const LNG = 89.215;

    private int $phone = 0;

    private function user(string $role = 'farmer', string $district = 'Rangpur'): User
    {
        $this->phone++;

        return User::create(['name' => "$role {$this->phone}", 'phone' => sprintf('0171%07d', $this->phone), 'password' => 'password', 'role' => $role, 'district' => $district]);
    }

    /** A small rice (or other crop) field `east`/`north` km from the test centre, with an active cycle. */
    private function field(User $farmer, float $east, float $north, string $crop = 'rice', ?array $weather = null, string $district = 'Rangpur'): Field
    {
        $lat = self::LAT + $north / 110.574;
        $lng = self::LNG + $east / (111.320 * cos(deg2rad(self::LAT)));
        $s = 0.001;
        $field = Field::create(['farmer_id' => $farmer->id, 'created_by' => $farmer->id, 'name' => 'Plot of '.$farmer->name, 'lat' => $lat + $s / 2, 'lng' => $lng + $s / 2,
            'area_acres' => 1, 'district' => $district, 'upazila' => 'Rangpur Sadar',
            'boundary' => ['type' => 'Polygon', 'coordinates' => [[[$lng, $lat], [$lng + $s, $lat], [$lng + $s, $lat + $s], [$lng, $lat + $s], [$lng, $lat]]]]]);
        CropCycle::create(['field_id' => $field->id, 'crop' => $crop, 'sown_on' => today()->subDays(40), 'expected_harvest_on' => today()->addDays(80)]);
        if ($weather) {
            $field->forceFill(['weather' => $weather])->saveQuietly();
        }

        return $field;
    }

    private function scan(Field $field, string $status = 'reviewed', float $confidence = 0.9, int $daysAgo = 1, string $label = 'rice_blast', ?string $verdict = 'treat'): Scan
    {
        $scan = Scan::create([
            'field_id' => $field->id, 'submitted_by' => $field->farmer_id, 'status' => $status,
            'verdict' => $status === 'reviewed' ? $verdict : null,
            'ai' => ['label' => $label, 'name_en' => 'Rice blast', 'name_bn' => 'ধানের ব্লাস্ট রোগ', 'confidence' => $confidence, 'severity' => 'high'],
        ]);
        $scan->forceFill(['created_at' => now()->subDays($daysAgo)])->saveQuietly();

        return $scan;
    }

    /** Three verified blast cases within ~1 km: an outbreak. */
    private function cluster(): array
    {
        return array_map(fn ($o) => $this->field($this->user(), ...$o), [[0, 0], [0.8, 0.3], [-0.5, 0.9]]);
    }

    private function blastWeather(): array
    {
        return ['cached' => false, 'daily' => array_map(fn ($d) => ['day' => today()->addDays($d)->toDateString(), 'high_c' => 30, 'humidity' => 95, 'rain_chance' => 60, 'wind_kph' => 5], range(0, 4))];
    }

    private function detect(): array
    {
        return app(OutbreakDetector::class)->detect();
    }

    public function test_cases_inside_the_radius_and_window_form_an_outbreak(): void
    {
        foreach ($this->cluster() as $f) {
            $this->scan($f);
        }

        $result = $this->detect();

        $this->assertSame(1, $result['detected']);
        $o = Outbreak::sole();
        $this->assertSame(['rice_blast', 'rice', 'Rangpur', 3, 3, 'active', 'new'], [$o->disease, $o->crop, $o->district, $o->case_count, $o->verified_count, $o->status, $o->trend]);
        $this->assertEqualsWithDelta(self::LAT, $o->center_lat, 0.02);
        $this->assertTrue(AuditLog::where('action', 'outbreak.detected')->exists());

        // A second run on the same data changes nothing and records no new event.
        $this->assertSame(1, $this->detect()['updated']);
        $this->assertSame(1, Outbreak::count());
        $this->assertSame(1, AuditLog::where('action', 'outbreak.detected')->count());
    }

    public function test_cases_outside_the_radius_or_window_do_not_cluster(): void
    {
        $this->scan($this->field($this->user(), 0, 0));
        $this->scan($this->field($this->user(), 0.8, 0.3));
        $this->scan($this->field($this->user(), 20, 0));                  // 20 km away
        $this->scan($this->field($this->user(), -0.5, 0.9), daysAgo: 30); // too old
        $this->scan($this->field($this->user(), 0.2, 0.2), 'reviewed', verdict: 'healthy'); // officer said healthy
        $this->scan($this->field($this->user(), 0.1, -0.2), 'pending', confidence: 0.4);    // AI unsure
        $this->scan($this->field($this->user(), -0.2, 0.1), label: 'brown_spot');           // other disease

        $this->assertSame(0, $this->detect()['detected']);
        $this->assertSame(0, Outbreak::count());
    }

    public function test_confident_ai_scans_count_at_lower_weight_but_never_alone(): void
    {
        // Six confident AI-only cases weigh 3, but with no officer confirmation it is not an outbreak.
        foreach ([[0, 0], [0.3, 0], [0, 0.3], [0.3, 0.3], [0.5, 0], [0, 0.5]] as $o) {
            $this->scan($this->field($this->user(), ...$o), 'pending', 0.9);
        }
        $this->assertSame(0, Outbreak::count() + $this->detect()['detected']);

        // Two verified + two confident AI cases = 3 weighted: an outbreak.
        Scan::query()->delete();
        $fields = Field::orderBy('id')->take(4)->get();
        $this->scan($fields[0]);
        $this->scan($fields[1]);
        $this->scan($fields[2], 'pending', 0.85);
        $this->scan($fields[3], 'pending', 0.85);
        $this->detect();
        $o = Outbreak::sole();
        $this->assertSame([4, 2, 3.0], [$o->case_count, $o->verified_count, $o->weighted_cases]);
    }

    public function test_nearby_farmers_growing_the_crop_are_alerted_once(): void
    {
        $cases = $this->cluster();
        foreach (array_slice($cases, 0, 3) as $f) {
            $this->scan($f);
        }
        $near = $this->user();
        $this->field($near, 1.5, 0.5);
        $this->field($near, 1.2, 0.2); // two fields: still one warning
        $potato = $this->user();
        $this->field($potato, 0.5, -0.5, 'potato');
        $far = $this->user();
        $this->field($far, 15, 0);

        $this->detect();
        $o = Outbreak::sole();

        $this->assertSame([$near->id], OutbreakAlert::pluck('user_id')->all());
        $sms = SmsLog::where('user_id', $near->id)->where('template', 'outbreak_nearby')->sole();
        $this->assertStringContainsString('ধানের ব্লাস্ট রোগ', $sms->body);
        $this->assertStringContainsString('কিমির মধ্যে', $sms->body);
        $this->assertSame('skipped_no_consent', $sms->status, 'no SMS consent: logged and shown in-app, not sent');
        $this->assertSame($sms->id, OutbreakAlert::sole()->sms_log_id);
        $this->assertTrue(AuditLog::where('action', 'outbreak.alerted')->exists());

        // The outbreak grows: farmers already warned are not warned again; a new one in range is.
        $this->scan($this->field($this->user(), 0.4, -0.4));
        $late = $this->user();
        $this->field($late, -1.0, 1.5);
        $this->detect();

        $this->assertSame(1, Outbreak::count());
        $this->assertSame(4, $o->fresh()->case_count);
        $this->assertSame(1, OutbreakAlert::where('user_id', $near->id)->count());
        $this->assertSame(1, SmsLog::where('user_id', $near->id)->where('template', 'outbreak_nearby')->count());
        $this->assertTrue(OutbreakAlert::where('user_id', $late->id)->exists());
        $this->assertTrue(AuditLog::where('action', 'outbreak.grew')->exists());

        Sanctum::actingAs($near);
        $this->getJson('/api/outbreaks/nearby')->assertOk()
            ->assertJsonPath('outbreaks.0.disease', 'rice_blast')
            ->assertJsonPath('outbreaks.0.my_field.name', 'Plot of '.$near->name);
        $this->getJson('/api/alerts')->assertOk()->assertJsonPath('alerts.0.type', 'outbreak_nearby');
    }

    public function test_other_farmers_never_see_case_fields_or_names(): void
    {
        $cases = $this->cluster();
        foreach ($cases as $f) {
            $this->scan($f);
        }
        $this->detect();

        Sanctum::actingAs($this->user());
        $res = $this->getJson('/api/outbreaks')->assertOk();
        $item = $res->json('outbreaks.0');
        $this->assertArrayNotHasKey('cases', $item);
        $body = $res->getContent();
        foreach ($cases as $f) {
            $this->assertStringNotContainsString($f->name, $body);
            $this->assertStringNotContainsString((string) $f->farmer->name, $body);
            $this->assertStringNotContainsString('"field_id":'.$f->id, $body);
        }
        $this->assertStringNotContainsString('scan_ids', $body);
        // The centre sits on the 0.05° privacy grid and the circle is padded.
        $this->assertEqualsWithDelta(0, fmod(round($item['center']['lat'] / 0.05, 6), 1), 1e-6);
        $this->assertEqualsWithDelta(0, fmod(round($item['center']['lng'] / 0.05, 6), 1), 1e-6);
        $this->assertGreaterThanOrEqual(3, $item['radius_km']);
        $this->getJson('/api/outbreaks/'.$item['id'])->assertOk()->assertJsonMissingPath('outbreak.cases');

        // The district's officer sees the case fields; an officer elsewhere does not.
        Sanctum::actingAs($this->user('officer'));
        $this->getJson('/api/outbreaks')->assertOk()->assertJsonCount(3, 'outbreaks.0.cases');
        Sanctum::actingAs($this->user('officer', 'Dhaka'));
        $this->getJson('/api/outbreaks')->assertOk()->assertJsonMissingPath('outbreaks.0.cases');
        $this->getJson('/api/outbreaks?district=Dhaka')->assertOk()->assertJsonCount(0, 'outbreaks');
    }

    public function test_risk_is_proximity_times_weather_favourability(): void
    {
        $w = app(DiseaseWeather::class);
        $blast = config('outbreak.diseases.rice_blast');
        $good = $w->score($this->blastWeather(), $blast);
        $this->assertGreaterThan(0.9, $good['fav']); // night ≈ 22 °C, RH 95 %, drizzle
        $dry = ['daily' => [['day' => 'x', 'high_c' => 38, 'humidity' => 40, 'rain_chance' => 0, 'wind_kph' => 5]]];
        $this->assertLessThan(0.15, $w->score($dry, $blast)['fav']);
        $this->assertNull($w->score(null, $blast));
        $this->assertSame(0.5, $w->ruleScore(88, ['factor' => 'humidity', 'min' => 90, 'soft' => 4]));

        foreach ($this->cluster() as $f) {
            $f->forceFill(['weather' => $this->blastWeather()])->saveQuietly();
            $this->scan($f);
        }
        // A rice district ~200 km away with the same weather but no outbreak.
        $this->field($this->user('farmer', 'Dhaka'), 150, -150, 'rice', $this->blastWeather(), 'Dhaka');

        $this->detect();
        $o = Outbreak::sole();
        $this->assertSame('high', $o->risk_level);
        $this->assertStringContainsString('রাতের তাপমাত্রা', $o->why_bn);

        Sanctum::actingAs($this->user('admin'));
        $rows = collect($this->getJson('/api/outbreaks/risk')->assertOk()->json('districts'))->keyBy('district');
        $this->assertSame('high', $rows['Rangpur']['level']);
        $this->assertSame(1.0, (float) $rows['Rangpur']['proximity']);
        $this->assertCount(5, $rows['Rangpur']['days']);
        $this->assertSame(3, $rows['Rangpur']['cases']);
        $this->assertNotEmpty($rows['Rangpur']['why_bn']);
        // Same weather, no outbreak nearby: only the background share of the risk.
        $this->assertEqualsWithDelta(config('outbreak.risk.background_proximity') * $rows['Dhaka']['favourability'], $rows['Dhaka']['risk'], 0.01);
        $this->assertSame(0, $rows['Dhaka']['cases']);
        $this->assertNotSame('high', $rows['Dhaka']['level']);
        $this->assertStringContainsString('কাছাকাছি কোনো প্রাদুর্ভাব নেই', $rows['Dhaka']['why_bn']);
    }

    public function test_an_officer_verdict_triggers_detection(): void
    {
        $fields = $this->cluster();
        $this->scan($fields[0]);
        $this->scan($fields[1]);
        $pending = $this->scan($fields[2], 'pending', 0.6); // too unsure to count until confirmed
        $this->detect();
        $this->assertSame(0, Outbreak::count());

        Sanctum::actingAs($this->user('officer'));
        $this->postJson("/api/scans/{$pending->id}/review", ['verdict' => 'treat', 'title' => 'ব্লাস্ট', 'body' => 'BRRI/DAE নির্দেশনা দেখুন।'])->assertOk();

        $this->assertSame(3, Outbreak::active()->sole()->verified_count);
    }

    public function test_demo_command_seeds_a_rangpur_blast_cluster_idempotently(): void
    {
        $this->artisan('agrinest:demo:outbreak')->assertSuccessful();
        $this->artisan('agrinest:demo:outbreak')->assertSuccessful();

        $o = Outbreak::active()->sole();
        $this->assertSame(['rice_blast', 'Rangpur', 4, 3], [$o->disease, $o->district, $o->case_count, $o->verified_count]);
        $this->assertSame(2, OutbreakAlert::count());
        $this->assertSame(0, SmsLog::where('status', '!=', 'skipped_no_consent')->where('template', 'outbreak_nearby')->count());
        $this->assertTrue((bool) User::where('phone', '01700000094')->value('is_demo'));
    }

    public function test_clusterer_uses_haversine_and_time_window(): void
    {
        $c = new SpaceTimeClusterer;
        $t = now()->getTimestamp();
        $p = fn ($lat, $lng, $dt = 0) => ['lat' => $lat, 'lng' => $lng, 'weight' => 1.0, 't' => $t - $dt];
        $this->assertEqualsWithDelta(111.2, SpaceTimeClusterer::km(25, 89, 26, 89), 0.2);

        $groups = $c->cluster([$p(25.0, 89.0), $p(25.01, 89.0), $p(25.0, 89.01), $p(25.5, 89.0), $p(25.0, 89.02, 86400 * 30)], 5, 3, 86400 * 14);
        $this->assertCount(1, $groups);
        $this->assertEqualsCanonicalizing([0, 1, 2], $groups[0]);
    }
}
