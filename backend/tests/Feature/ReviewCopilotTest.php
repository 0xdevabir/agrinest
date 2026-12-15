<?php

namespace Tests\Feature;

use App\Models\Field;
use App\Models\Scan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** G2: the Copilot drafts the officer's verdict from BRRI/DAE steps and the field's record. */
class ReviewCopilotTest extends TestCase
{
    use RefreshDatabase;

    private Field $field;

    private User $officer;

    protected function setUp(): void
    {
        parent::setUp();
        $farmer = User::create(['name' => 'Rahim', 'phone' => '01711000001', 'password' => 'password', 'role' => 'farmer', 'district' => 'Rangpur'])->fresh();
        $this->field = Field::create(['farmer_id' => $farmer->id, 'created_by' => $farmer->id, 'name' => 'Paddy', 'lat' => 25.7, 'lng' => 89.3, 'area_acres' => 1, 'district' => 'Rangpur',
            'boundary' => ['type' => 'Polygon', 'coordinates' => [[[89.3, 25.7], [89.301, 25.7], [89.301, 25.701], [89.3, 25.7]]]]]);
        $this->officer = User::create(['name' => 'SAAO', 'phone' => '01711000002', 'password' => 'password', 'role' => 'officer', 'district' => 'Rangpur'])->fresh();
    }

    private function scan(string $label, array $extra = []): Scan
    {
        return Scan::create($extra + ['field_id' => $this->field->id, 'submitted_by' => $this->field->farmer_id, 'status' => 'pending',
            'ai' => ['label' => $label, 'severity' => config("agri.diseases.$label.severity"), 'source' => 'model', 'confidence' => 0.8]]);
    }

    public function test_the_draft_uses_brri_steps_and_never_a_dose(): void
    {
        $scan = $this->scan('rice_blast');
        Sanctum::actingAs($this->officer);

        $draft = $this->getJson("/api/scans/{$scan->id}/draft")->assertOk()->json('draft');
        $this->assertSame('urgent', $draft['verdict']);
        $this->assertSame('ধানের ব্লাস্ট রোগ', $draft['title_bn']);
        $this->assertStringContainsString(config('agri.diseases.rice_blast.steps_bn.0'), $draft['body_bn']);
        $this->assertStringContainsString(config('agri.chemical_note.bn'), $draft['body_bn']);
        $this->assertDoesNotMatchRegularExpression('/\d+\s*(ml|মিলি|গ্রাম|g\b|kg|কেজি)/u', $draft['body_bn'].$draft['body_en']);
    }

    public function test_it_redrafts_for_the_officers_diagnosis_and_adds_field_context(): void
    {
        $this->field->forceFill(['weather_risk' => 'high'])->save();
        $this->scan('brown_spot', ['status' => 'reviewed', 'verdict' => 'treat', 'officer_label' => 'brown_spot', 'reviewed_at' => now()->subDays(5)]);
        $scan = $this->scan('rice_blast');
        Sanctum::actingAs($this->officer);

        $draft = $this->getJson("/api/scans/{$scan->id}/draft?diagnosis=brown_spot")->assertOk()->json('draft');
        // Brown spot is "treat", but it came back within three weeks: one step more urgent.
        $this->assertSame('urgent', $draft['verdict']);
        $this->assertSame('brown_spot', $draft['diagnosis']);
        $this->assertSame(['officer_diagnosis', 'weather_risk', 'repeat_problem'], $draft['reasons']);
        $this->assertStringContainsString('স্প্রে করবেন না', $draft['body_bn']);
    }

    public function test_officers_outside_the_area_and_farmers_get_no_draft(): void
    {
        $scan = $this->scan('healthy');
        Sanctum::actingAs(User::create(['name' => 'Far', 'phone' => '01711000003', 'password' => 'password', 'role' => 'officer', 'district' => 'Dhaka'])->fresh());
        $this->getJson("/api/scans/{$scan->id}/draft")->assertForbidden();
        Sanctum::actingAs($this->field->farmer);
        $this->getJson("/api/scans/{$scan->id}/draft")->assertForbidden();
    }
}
