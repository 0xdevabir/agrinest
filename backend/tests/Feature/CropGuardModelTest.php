<?php

namespace Tests\Feature;

use App\Models\CropCycle;
use App\Models\Field;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Crop Guard's own classifier (ml/serve) as the first opinion, with officer corrections as labels. */
class CropGuardModelTest extends TestCase
{
    use RefreshDatabase;

    private User $farmer;

    private Field $field;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');
        Cache::flush();
        config(['services.vision.url' => 'http://vision.test', 'services.vision.token' => 'secret', 'services.nova.key' => 'bad']);
        $this->farmer = User::create(['name' => 'Rahim', 'phone' => '01711000001', 'password' => 'password', 'role' => 'farmer', 'district' => 'Rangpur'])->fresh();
        $this->field = Field::create(['farmer_id' => $this->farmer->id, 'created_by' => $this->farmer->id, 'name' => 'Paddy', 'lat' => 25.7, 'lng' => 89.3, 'area_acres' => 1, 'district' => 'Rangpur',
            'boundary' => ['type' => 'Polygon', 'coordinates' => [[[89.3, 25.7], [89.301, 25.7], [89.301, 25.701], [89.3, 25.7]]]]]);
        $this->cycle = CropCycle::create(['field_id' => $this->field->id, 'crop' => 'rice', 'sown_on' => today()->subDays(40), 'expected_harvest_on' => today()->addDays(80), 'status' => 'active']);
    }

    private CropCycle $cycle;

    private function model(array $reply, int $status = 200): void
    {
        Http::fake([
            'vision.test/*' => Http::response($reply, $status),
            '*' => Http::response(['error' => ['code' => 'invalid_api_key']], 401),
        ]);
    }

    private function scan(): array
    {
        Sanctum::actingAs($this->farmer);

        return $this->post("/api/fields/{$this->field->id}/scans", ['photos' => [UploadedFile::fake()->image('leaf.jpg', 80, 80)]], ['Accept' => 'application/json'])
            ->assertCreated()->json('scan');
    }

    private const BLAST = [
        'label' => 'rice_blast', 'confidence' => 0.91, 'severity' => 'high', 'unsure' => false, 'model_version' => 'cropguard-v1',
        'predictions' => [
            ['label' => 'rice_blast', 'confidence' => 0.91],
            ['label' => 'leaf_scald', 'confidence' => 0.05],
            ['label' => 'healthy', 'confidence' => 0.02],
        ],
        'quality' => [['flags' => []]],
    ];

    public function test_a_confident_model_answer_is_the_first_look(): void
    {
        $this->model(self::BLAST);
        $scan = $this->scan();

        $this->assertSame('model', $scan['ai']['source']);
        $this->assertSame('rice_blast', $scan['ai']['label']);
        $this->assertSame('ধানের ব্লাস্ট রোগ', $scan['ai']['name_bn']);
        $this->assertSame('high', $scan['ai']['severity']);
        $this->assertSame('cropguard-v1', $scan['ai']['model_version']);
        $this->assertCount(3, $scan['ai']['predictions']);
        $this->assertSame('পাতা ঝলসানো (লিফ স্ক্যাল্ড) রোগ', $scan['ai']['predictions'][1]['name_bn']);
        $this->assertFalse($scan['ai']['unsure']);
        $this->assertStringContainsString('91%', $scan['ai']['summary_en']);
        $this->assertNotEmpty($scan['ai']['chemical_note_bn']);

        Http::assertSent(fn ($r) => $r->url() === 'http://vision.test/predict' && $r->hasHeader('Authorization', 'Bearer secret'));
    }

    public function test_an_unsure_answer_goes_to_the_officer_but_keeps_its_severity_for_the_queue(): void
    {
        $this->model(['label' => 'tungro', 'confidence' => 0.41, 'unsure' => true, 'model_version' => 'cropguard-v1',
            'predictions' => [['label' => 'tungro', 'confidence' => 0.41], ['label' => 'healthy', 'confidence' => 0.3]],
            'quality' => [['flags' => ['blurry']]]]);
        $scan = $this->scan();

        $this->assertSame('unknown', $scan['ai']['label']);
        $this->assertTrue($scan['ai']['unsure']);
        $this->assertSame('high', $scan['ai']['severity']);
        $this->assertSame(['blurry'], $scan['ai']['quality_flags']);
        $this->assertSame('ফোন স্থির রেখে পাতার ওপর ট্যাপ করে ফোকাস করুন', $scan['ai']['steps_bn'][0]);
        $this->assertSame('pending', $scan['status']);
    }

    public function test_when_the_model_is_down_scans_fall_back_and_it_is_skipped_for_a_minute(): void
    {
        $this->model(['error' => 'boom'], 500);
        $this->assertSame('color-rules', $this->scan()['ai']['source']);
        $this->assertTrue(Cache::has('vision:down'));

        $this->scan();
        // Two tries on the first scan (retry), none on the second.
        $this->assertCount(2, Http::recorded(fn ($r) => str_starts_with($r->url(), 'http://vision.test')));
    }

    public function test_without_a_vision_url_the_model_is_not_called(): void
    {
        config(['services.vision.url' => null]);
        $this->model(self::BLAST);
        $this->assertSame('color-rules', $this->scan()['ai']['source']);
        Http::assertNotSent(fn ($r) => str_starts_with($r->url(), 'http://vision.test'));
    }

    public function test_the_rice_model_is_never_asked_about_other_crops(): void
    {
        $this->cycle->update(['crop' => 'potato']);
        $this->model(self::BLAST);
        $this->assertSame('color-rules', $this->scan()['ai']['source']);
        Http::assertNotSent(fn ($r) => str_starts_with($r->url(), 'http://vision.test'));
    }

    public function test_officer_corrections_are_stored_and_exported_as_training_labels(): void
    {
        $this->model(self::BLAST);
        $id = $this->scan()['id'];

        Sanctum::actingAs(User::create(['name' => 'SAAO', 'phone' => '01711000002', 'password' => 'password', 'role' => 'officer', 'district' => 'Rangpur'])->fresh());
        $this->postJson("/api/scans/$id/review", ['verdict' => 'treat', 'diagnosis' => 'not_a_disease', 'title' => 'x', 'body' => 'y'])->assertUnprocessable();
        $this->postJson("/api/scans/$id/review", ['verdict' => 'treat', 'diagnosis' => 'leaf_scald', 'title' => 'Leaf scald', 'body' => 'BRRI advice'])
            ->assertOk()->assertJsonPath('scan.officer_label', 'leaf_scald');
        $this->getJson('/api/catalog')->assertOk()->assertJsonFragment(['id' => 'tungro', 'bn' => 'ধানের টুংরো রোগ']);

        $dir = sys_get_temp_dir().'/agrinest-labels-'.uniqid();
        $this->artisan('agrinest:export-labels', ['dir' => $dir])->expectsOutputToContain('AI and officer agreed on 0 scans')->assertSuccessful();
        $csv = array_map('str_getcsv', file("$dir/labels.csv"));
        $this->assertSame(['leaf_scald', 'rice_blast', '0'], [$csv[1][2], $csv[1][3], $csv[1][7]]);
        $this->assertFileExists("$dir/{$csv[1][1]}");
        array_map('unlink', glob("$dir/leaf_scald/*"));
        rmdir("$dir/leaf_scald");
        unlink("$dir/labels.csv");
        rmdir($dir);
    }
}
