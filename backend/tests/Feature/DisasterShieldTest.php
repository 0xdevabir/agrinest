<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\CropCycle;
use App\Models\DamageReport;
use App\Models\DisasterEvent;
use App\Models\Field;
use App\Models\SmsLog;
use App\Models\User;
use App\Services\Agronomy;
use App\Services\Disaster\LossEstimator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DisasterShieldTest extends TestCase
{
    use RefreshDatabase;

    private int $phone = 1711000000;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Storage::fake('local');
        Storage::fake('public');
    }

    private function user(string $role, string $district = 'Sunamganj', array $extra = []): User
    {
        return User::create($extra + ['name' => ucfirst($role).' '.$this->phone, 'phone' => '0'.($this->phone++), 'password' => 'password', 'role' => $role, 'district' => $district]);
    }

    private function field(User $farmer, ?string $upazila = 'Tahirpur', ?string $crop = 'rice', float $acres = 2.0): Field
    {
        $field = Field::create(['farmer_id' => $farmer->id, 'created_by' => $farmer->id, 'name' => 'Haor Plot', 'lat' => 25.08, 'lng' => 91.17, 'area_acres' => $acres,
            'district' => $farmer->district, 'upazila' => $upazila, 'village' => 'Matian',
            'boundary' => ['type' => 'Polygon', 'coordinates' => [[[91.17, 25.08], [91.171, 25.08], [91.171, 25.081], [91.17, 25.08]]]]]);
        if ($crop) {
            CropCycle::create(['field_id' => $field->id, 'crop' => $crop, 'sown_on' => today()->subDays(60), 'expected_harvest_on' => today()->addDays(60), 'status' => 'active']);
        }

        return $field;
    }

    private function event(array $attrs = []): DisasterEvent
    {
        return DisasterEvent::create($attrs + ['type' => 'flood', 'name' => 'Haor flood', 'districts' => ['Sunamganj'], 'upazilas' => [], 'starts_on' => today()->subDay(), 'ends_on' => today()->addDays(5), 'status' => 'active', 'source' => 'manual']);
    }

    private function fileReport(User $as, DisasterEvent $event, Field $field, int $pct = 50, array $extra = []): DamageReport
    {
        Sanctum::actingAs($as);
        $id = $this->post("/api/disasters/{$event->id}/reports", $extra + ['field_id' => $field->id, 'damage_type' => 'submerged', 'loss_pct' => $pct], ['Accept' => 'application/json'])
            ->assertCreated()->json('report.id');

        return DamageReport::findOrFail($id);
    }

    public function test_officer_declares_for_own_district_only_and_farmers_are_notified_in_app(): void
    {
        $officer = $this->user('officer');
        $farmer = $this->user('farmer');
        $this->field($farmer);
        $outsider = $this->user('farmer', 'Dhaka');
        $this->field($outsider, null);

        Sanctum::actingAs($farmer);
        $this->postJson('/api/disasters', ['type' => 'flood', 'name' => 'x', 'districts' => ['Sunamganj'], 'starts_on' => today()->toDateString()])->assertForbidden();

        Sanctum::actingAs($officer);
        $this->postJson('/api/disasters', ['type' => 'flood', 'name' => 'x', 'districts' => ['Sylhet'], 'starts_on' => today()->toDateString()])->assertForbidden();
        $this->postJson('/api/disasters', ['type' => 'flood', 'name' => 'x', 'districts' => ['Atlantis'], 'starts_on' => today()->toDateString()])->assertUnprocessable();
        // Bangla spelling is normalised to the canonical district.
        $event = $this->postJson('/api/disasters', ['type' => 'flood', 'name' => 'হাওর বন্যা', 'districts' => ['সুনামগঞ্জ'], 'upazilas' => ['Tahirpur'], 'starts_on' => today()->toDateString(), 'ends_on' => today()->addDays(3)->toDateString()])
            ->assertCreated()->assertJsonPath('event.districts', ['Sunamganj'])->assertJsonPath('event.status', 'active')->json('event');

        $this->assertTrue(AuditLog::where('action', 'disaster_event.created')->exists());
        $this->assertSame(1, SmsLog::where('user_id', $farmer->id)->where('template', 'disaster_report')->count());
        $this->assertSame(0, SmsLog::where('user_id', $outsider->id)->count());
        $this->assertNotNull(DisasterEvent::find($event['id'])->notified_at);

        // The farmer's list shows their affected land, for the home banner.
        Sanctum::actingAs($farmer);
        $list = $this->getJson('/api/disasters')->assertOk()->json('events');
        $this->assertCount(1, $list[0]['my_fields']);
        $this->assertNull($list[0]['my_fields'][0]['report_id']);
    }

    public function test_farmer_reports_in_two_taps_and_loss_is_yield_times_share_times_price(): void
    {
        $farmer = $this->user('farmer');
        $field = $this->field($farmer, 'Tahirpur', 'rice', 3.0);
        $event = $this->event(['upazilas' => ['Tahirpur']]);

        $report = $this->fileReport($farmer, $event, $field, 40);

        $expected = (int) app(Agronomy::class)->estimateYield($field->fresh(), $field->activeCycle)['mid_kg'];
        $this->assertGreaterThan(0, $expected);
        $this->assertSame($expected, $report->expected_kg);
        $this->assertSame('rice', $report->crop);
        $this->assertSame('reference', $report->price_source); // no DAM price stored in the test database
        $this->assertEquals(config('agri.crops.rice.price'), $report->price_per_kg);
        $this->assertSame((int) round($expected * 0.4), $report->loss_kg);
        $this->assertEqualsWithDelta($report->loss_kg * $report->price_per_kg, $report->loss_bdt, 0.01);
        $this->assertSame('pending', $report->status);
        $this->assertSame('Sunamganj', $report->district);
        $this->assertTrue(AuditLog::where('action', 'damage_report.created')->where('subject_id', $report->id)->exists());

        // Once per field per event.
        $this->postJson("/api/disasters/{$event->id}/reports", ['field_id' => $field->id, 'damage_type' => 'submerged', 'loss_pct' => 10])->assertStatus(409);
    }

    public function test_loss_math_and_price_fallback_chain(): void
    {
        $estimator = app(LossEstimator::class);
        $this->assertSame(['loss_kg' => 1500, 'loss_bdt' => 45000.0], $estimator->loss(3000, 30, 50));
        $this->assertSame(['loss_kg' => 3000, 'loss_bdt' => 90000.0], $estimator->loss(3000, 30, 140)); // clamped to 100 %
        $this->assertSame(['loss_kg' => 0, 'loss_bdt' => 0.0], $estimator->loss(3000, 30, 0));
        $this->assertSame([30.0, 'reference'], $estimator->price('rice'));
        $this->assertSame([(float) config('disaster.fallback_price_per_kg'), 'fallback'], $estimator->price('no-such-crop'));
    }

    public function test_reports_are_refused_outside_the_area_after_close_and_for_others_land(): void
    {
        $farmer = $this->user('farmer');
        $other = $this->user('farmer');
        $event = $this->event(['upazilas' => ['Tahirpur']]);
        $outside = $this->field($farmer, 'Derai');
        $othersField = $this->field($other);

        Sanctum::actingAs($farmer);
        $this->postJson("/api/disasters/{$event->id}/reports", ['field_id' => $outside->id, 'damage_type' => 'submerged', 'loss_pct' => 50])->assertUnprocessable();
        $this->postJson("/api/disasters/{$event->id}/reports", ['field_id' => $othersField->id, 'damage_type' => 'submerged', 'loss_pct' => 50])->assertNotFound();

        // No crop on record: the farmer must say which crop was lost.
        $bare = $this->field($farmer, 'Tahirpur', null);
        $this->postJson("/api/disasters/{$event->id}/reports", ['field_id' => $bare->id, 'damage_type' => 'submerged', 'loss_pct' => 50])->assertUnprocessable();
        $this->postJson("/api/disasters/{$event->id}/reports", ['field_id' => $bare->id, 'damage_type' => 'submerged', 'loss_pct' => 50, 'crop' => 'potato'])
            ->assertCreated()->assertJsonPath('report.crop', 'potato');

        $event->update(['status' => 'closed']);
        $fresh = $this->field($farmer);
        $this->postJson("/api/disasters/{$event->id}/reports", ['field_id' => $fresh->id, 'damage_type' => 'submerged', 'loss_pct' => 50])->assertUnprocessable();
    }

    public function test_agent_reports_on_behalf_of_their_farmer(): void
    {
        $agent = $this->user('agent');
        $farmer = $this->user('farmer', 'Sunamganj', ['agent_id' => $agent->id]);
        $stranger = $this->user('farmer');
        $event = $this->event();

        $report = $this->fileReport($agent, $event, $this->field($farmer));
        $this->assertSame($farmer->id, $report->farmer_id);
        $this->assertSame($agent->id, $report->submitted_by);

        $this->postJson("/api/disasters/{$event->id}/reports", ['field_id' => $this->field($stranger)->id, 'damage_type' => 'submerged', 'loss_pct' => 50])->assertNotFound();
    }

    public function test_only_the_district_officer_verifies_and_every_verdict_is_audited(): void
    {
        $farmer = $this->user('farmer');
        $event = $this->event(['districts' => ['Sunamganj', 'Sylhet']]);
        $report = $this->fileReport($farmer, $event, $this->field($farmer), 80);
        $officer = $this->user('officer');
        $otherOfficer = $this->user('officer', 'Sylhet');
        $admin = $this->user('admin', 'Dhaka');

        foreach ([$farmer, $otherOfficer, $admin] as $who) {
            Sanctum::actingAs($who);
            $this->postJson("/api/damage-reports/{$report->id}/verify", ['action' => 'approve'])->assertForbidden();
        }

        Sanctum::actingAs($officer);
        // Adjusting or rejecting needs a reason.
        $this->postJson("/api/damage-reports/{$report->id}/verify", ['action' => 'adjust', 'loss_pct' => 50])->assertUnprocessable();
        $this->postJson("/api/damage-reports/{$report->id}/verify", ['action' => 'adjust', 'loss_pct' => 50, 'note' => 'Field visit: half lost'])
            ->assertOk()->assertJsonPath('report.status', 'adjusted')->assertJsonPath('report.verified_loss_pct', 50);
        $report->refresh();
        $this->assertSame((int) round($report->expected_kg * 0.5), $report->verified_loss_kg);
        $this->assertEqualsWithDelta($report->verified_loss_kg * $report->price_per_kg, $report->verified_loss_bdt, 0.01);
        $this->assertSame($officer->id, $report->reviewed_by);
        $this->assertTrue(AuditLog::where('action', 'damage_report.adjusted')->where('subject_id', $report->id)->exists());

        // A verdict is final.
        $this->postJson("/api/damage-reports/{$report->id}/verify", ['action' => 'reject', 'note' => 'x'])->assertStatus(409);

        // Officers see phones of farmers they must call; the farmer's own view and agents do not.
        $this->getJson('/api/damage-reports?status=verified')->assertOk()->assertJsonPath('reports.0.farmer.phone', $farmer->phone);
        Sanctum::actingAs($farmer);
        $this->assertArrayNotHasKey('phone', $this->getJson('/api/damage-reports')->json('reports.0.farmer'));
        Sanctum::actingAs($otherOfficer);
        $this->assertSame([], $this->getJson('/api/damage-reports')->json('reports'));
        Sanctum::actingAs($admin);
        $this->assertSame([], $this->getJson('/api/damage-reports')->json('reports'));
    }

    public function test_summary_aggregates_by_district_and_upazila_without_people(): void
    {
        $event = $this->event(['districts' => ['Sunamganj', 'Sylhet']]);
        $a = $this->user('farmer');
        $b = $this->user('farmer');
        $c = $this->user('farmer', 'Sylhet');
        $r1 = $this->fileReport($a, $event, $this->field($a, 'Tahirpur', 'rice', 2.47105), 100);
        $r2 = $this->fileReport($b, $event, $this->field($b, 'Derai', 'rice'), 50);
        $r3 = $this->fileReport($b, $event, $this->field($b, 'Derai', 'potato'), 30);
        $r4 = $this->fileReport($c, $event, $this->field($c, 'Companiganj', 'rice'), 60);

        $officer = $this->user('officer');
        Sanctum::actingAs($officer);
        $this->postJson("/api/damage-reports/{$r1->id}/verify", ['action' => 'approve'])->assertOk();
        $this->postJson("/api/damage-reports/{$r3->id}/verify", ['action' => 'reject', 'note' => 'not flood damage'])->assertOk();

        $admin = $this->user('admin', 'Dhaka');
        Sanctum::actingAs($admin);
        $s = $this->getJson("/api/disasters/{$event->id}/summary")->assertOk()->json('summary');
        $this->assertSame('national', $s['scope']);
        $this->assertSame(4, $s['totals']['reports']);
        $this->assertSame(1, $s['totals']['verified']);
        $this->assertSame(2, $s['totals']['pending']);
        $this->assertSame(1, $s['totals']['rejected']);
        $this->assertSame(3, $s['totals']['farmers']); // b counted once; rejected-only farmers would not count
        $this->assertSame($r1->fresh()->verified_loss_kg, $s['totals']['verified_loss_kg']);
        $this->assertEqualsWithDelta($r1->fresh()->verified_loss_bdt, $s['totals']['verified_loss_bdt'], 0.01);
        $this->assertEqualsWithDelta(1.0, $s['totals']['verified_hectares'], 0.01); // 2.47105 acres

        $sunamganj = collect($s['districts'])->firstWhere('district', 'Sunamganj');
        $this->assertSame(3, $sunamganj['reports']);
        $this->assertSame(2, $sunamganj['farmers']);
        $derai = collect($sunamganj['upazilas'])->firstWhere('upazila', 'Derai');
        $this->assertSame(1, $derai['pending']);
        $this->assertSame(1, $derai['rejected']);
        $this->assertSame($r2->loss_kg, $derai['claimed_loss_kg']); // the rejected potato claim is not counted
        $this->assertSame(['rice', 'potato'], collect($derai['crops'])->pluck('crop')->sortDesc()->values()->all());
        $json = json_encode($s);
        foreach ([$a, $b, $c] as $f) {
            $this->assertStringNotContainsString($f->phone, $json);
            $this->assertStringNotContainsString($f->name, $json);
        }

        // The officer sees their district only; farmers see no summary.
        Sanctum::actingAs($officer);
        $mine = $this->getJson("/api/disasters/{$event->id}/summary")->assertOk()->json('summary');
        $this->assertSame('Sunamganj', $mine['scope']);
        $this->assertSame(['Sunamganj'], array_column($mine['districts'], 'district'));
        Sanctum::actingAs($a);
        $this->getJson("/api/disasters/{$event->id}/summary")->assertForbidden();
        $this->assertNotNull($r4->id);
    }

    public function test_csv_export_is_formula_safe_carries_the_audit_head_and_phones_only_for_officers(): void
    {
        $event = $this->event(['name' => '=HYPERLINK("http://evil")']);
        $farmer = $this->user('farmer', 'Sunamganj', ['name' => '@SUM(1+1)']);
        $field = $this->field($farmer, '+Tahirpur');
        $event->update(['upazilas' => []]);
        $this->fileReport($farmer, $event, $field, 50);

        $admin = $this->user('admin', 'Dhaka');
        Sanctum::actingAs($admin);
        $res = $this->get("/api/disasters/{$event->id}/export.csv?detail=1")->assertOk();
        $csv = $res->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString("'+Tahirpur", $csv);
        $this->assertStringNotContainsString($farmer->phone, $csv); // admin: aggregates only, even with detail=1
        $entry = AuditLog::where('action', 'disaster.exported')->latest('id')->firstOrFail();
        $this->assertStringContainsString('audit_chain_head,'.$entry->hash, $csv);
        $this->assertStringContainsString('audit_chain_ok,yes', $csv);
        $this->assertNotEmpty($entry->changes['after']['content_sha256'] ?? null);
        foreach (preg_split('/\R/', $csv) as $line) {
            $this->assertDoesNotMatchRegularExpression('/(^|,)"?[=+\-@]/u', $line);
        }

        $officer = $this->user('officer');
        Sanctum::actingAs($officer);
        $detail = $this->get("/api/disasters/{$event->id}/export.csv?detail=1")->assertOk()->streamedContent();
        $this->assertStringContainsString($farmer->phone, $detail);
        $this->assertStringContainsString("'@SUM(1+1)", $detail);

        $html = $this->get("/api/disasters/{$event->id}/report")->assertOk()->assertHeader('Cache-Control', 'no-store, private')->getContent();
        $this->assertStringContainsString('ফসলের ক্ষয়ক্ষতির প্রতিবেদন', $html);
        $this->assertStringContainsString(AuditLog::where('action', 'disaster.exported')->latest('id')->value('hash'), $html);

        Sanctum::actingAs($farmer);
        $this->get("/api/disasters/{$event->id}/export.csv")->assertForbidden();
    }

    public function test_photos_are_private_exif_free_and_only_for_people_who_may_see_the_report(): void
    {
        if (! function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('GD is not installed.');
        }
        $farmer = $this->user('farmer');
        $event = $this->event();

        // A JPEG carrying an EXIF APP1 segment with a GPS-like marker.
        $img = imagecreatetruecolor(40, 30);
        ob_start();
        imagejpeg($img);
        $jpeg = (string) ob_get_clean();
        $exif = "Exif\0\0".'MM'."\0\x2a\0\0\0\x08".'GPSLatitude=25.0850';
        $withExif = substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2);
        $this->assertStringContainsString('GPSLatitude', $withExif);
        $photo = UploadedFile::fake()->createWithContent('field.jpg', $withExif);

        $report = $this->fileReport($farmer, $event, $this->field($farmer), 70, ['photos' => [$photo], 'note' => 'জমি পানির নিচে']);
        $this->assertCount(1, $report->photos);
        $path = $report->photos[0];
        Storage::disk('local')->assertExists($path);
        Storage::disk('public')->assertMissing($path);
        $stored = Storage::disk('local')->get($path);
        $this->assertStringNotContainsString('GPSLatitude', $stored);
        $this->assertStringNotContainsString('Exif', $stored);
        $this->assertNotFalse(imagecreatefromstring($stored));
        $this->assertSame(1, $this->getJson('/api/damage-reports')->json('reports.0.photos'));
        $this->assertStringNotContainsString($path, $this->getJson('/api/damage-reports')->getContent());

        $this->get("/api/damage-reports/{$report->id}/photos/0")->assertOk()->assertHeader('Content-Type', 'image/jpeg')->assertHeader('Cache-Control', 'no-store, private');
        $this->get("/api/damage-reports/{$report->id}/photos/1")->assertNotFound();

        Sanctum::actingAs($this->user('officer'));
        $this->get("/api/damage-reports/{$report->id}/photos/0")->assertOk();
        foreach ([$this->user('farmer'), $this->user('officer', 'Sylhet'), $this->user('admin', 'Dhaka')] as $who) {
            Sanctum::actingAs($who);
            $this->get("/api/damage-reports/{$report->id}/photos/0")->assertNotFound();
        }

        // A file that is not an image is refused.
        Sanctum::actingAs($farmer);
        $this->postJson("/api/disasters/{$event->id}/reports", ['field_id' => $this->field($farmer)->id, 'damage_type' => 'submerged', 'loss_pct' => 70,
            'photos' => [UploadedFile::fake()->createWithContent('x.jpg', '<?php echo 1;')]])->assertUnprocessable();
    }

    public function test_weather_risk_suggests_an_event_that_notifies_nobody_until_confirmed(): void
    {
        $farmer = $this->user('farmer');
        foreach (range(1, 3) as $i) {
            $f = $this->field($farmer);
            $f->forceFill(['weather_risk' => 'high', 'weather' => ['daily' => array_fill(0, 5, ['rain_chance' => 90, 'wind_kph' => 10, 'high_c' => 30, 'humidity' => 70])]])->save();
        }
        $this->artisan('agrinest:disasters:suggest')->assertSuccessful();
        $event = DisasterEvent::where('status', 'suggested')->firstOrFail();
        $this->assertSame(['Sunamganj'], $event->districts);
        $this->assertSame(0, SmsLog::where('template', 'disaster_report')->count());
        // Running again does not duplicate an open suggestion.
        $this->artisan('agrinest:disasters:suggest')->assertSuccessful();
        $this->assertSame(1, DisasterEvent::count());

        Sanctum::actingAs($farmer);
        $this->assertSame([], $this->getJson('/api/disasters')->json('events'));
        $this->getJson("/api/disasters/{$event->id}")->assertNotFound();

        Sanctum::actingAs($this->user('officer'));
        $this->postJson("/api/disasters/{$event->id}/activate")->assertOk()->assertJsonPath('event.status', 'active');
        $this->assertSame(1, SmsLog::where('user_id', $farmer->id)->where('template', 'disaster_report')->count());
    }

    public function test_demo_flood_command_is_idempotent(): void
    {
        $this->user('admin', 'Dhaka');
        $this->user('officer', 'Sylhet');

        $this->artisan('agrinest:demo:flood')->assertSuccessful();
        $counts = [DisasterEvent::count(), DamageReport::count(), User::count(), Field::count()];
        $this->artisan('agrinest:demo:flood')->assertSuccessful();
        $this->assertSame($counts, [DisasterEvent::count(), DamageReport::count(), User::count(), Field::count()]);

        $event = DisasterEvent::firstOrFail();
        $this->assertTrue($event->is_demo);
        $this->assertSame('active', $event->status);
        $this->assertTrue(DamageReport::where('is_demo', false)->doesntExist());
        $this->assertGreaterThan(0, DamageReport::whereIn('status', DamageReport::VERIFIED)->count());
        $this->assertGreaterThan(0, DamageReport::where('status', 'pending')->count());
        $this->assertTrue((bool) User::where('phone', '01700000090')->value('is_demo'));
        // Every verdict came from an officer of the report's own district.
        foreach (DamageReport::whereNotNull('reviewed_by')->with('reviewer')->get() as $r) {
            $this->assertSame($r->district, $r->reviewer->district);
        }
        $this->assertSame(0, SmsLog::where('template', 'disaster_report')->count()); // the demo never texts anyone unless asked
    }
}
