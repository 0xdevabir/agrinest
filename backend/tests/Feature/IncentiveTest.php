<?php

namespace Tests\Feature;

use App\Models\CropCycle;
use App\Models\Field;
use App\Models\IncentiveBeneficiary;
use App\Models\User;
use App\Services\Sms\SmsSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** G1: eligible farmers come from the land record, officers approve, and handover needs the farmer's code. */
class IncentiveTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    /** @var list<string> */
    private array $texts = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.sms.driver' => 'http']);
        $texts = &$this->texts;
        $this->app->instance(SmsSender::class, new class($texts) implements SmsSender
        {
            public function __construct(private array &$texts) {}

            public function send(string $to, string $message): array
            {
                $this->texts[] = $message;

                return ['ok' => true, 'response' => 'ok', 'message_id' => null];
            }

            public function name(): string
            {
                return 'fake';
            }
        });
    }

    private function farmer(float $acres, string $crop = 'rice', string $upazila = 'Mithapukur', string $union = 'Balarhat', ?string $created = null): User
    {
        $this->n++;
        $farmer = User::create(['name' => "F{$this->n}", 'phone' => sprintf('0171100%04d', $this->n), 'password' => 'password', 'role' => 'farmer', 'district' => 'Rangpur'])->fresh();
        $field = Field::create(['farmer_id' => $farmer->id, 'created_by' => $farmer->id, 'name' => "L{$this->n}", 'lat' => 25.7, 'lng' => 89.3, 'area_acres' => $acres, 'district' => 'Rangpur', 'upazila' => $upazila, 'union_name' => $union,
            'boundary' => ['type' => 'Polygon', 'coordinates' => [[[89.3, 25.7], [89.301, 25.7], [89.301, 25.701], [89.3, 25.7]]]]]);
        $field->forceFill(['created_at' => $created ?? now()->subMonths(3)])->saveQuietly();
        CropCycle::create(['field_id' => $field->id, 'crop' => $crop, 'sown_on' => today()->subDays(20), 'expected_harvest_on' => today()->addDays(90), 'status' => 'active']);

        return $farmer;
    }

    private function officer(string $level, array $extra = []): User
    {
        $this->n++;

        return User::create($extra + ['name' => "O{$this->n}", 'phone' => sprintf('0181100%04d', $this->n), 'password' => 'password', 'role' => 'officer', 'district' => 'Rangpur', 'officer_level' => $level])->fresh();
    }

    private function program(): int
    {
        Sanctum::actingAs($this->officer('district'));

        return $this->postJson('/api/incentives', [
            'name_bn' => 'বোরো বীজ প্রণোদনা ২০২৬', 'crop' => 'rice', 'max_acres' => 2.5,
            'items' => [['name_bn' => 'ধান বীজ', 'qty' => 5, 'unit' => 'kg'], ['name_bn' => 'ডিএপি সার', 'qty' => 10, 'unit' => 'kg']],
        ])->assertCreated()->json('program.id');
    }

    public function test_eligible_farmers_come_from_the_land_record(): void
    {
        $small = $this->farmer(1.2);
        $this->farmer(4);                    // above the size limit
        $this->farmer(1, 'potato');          // other crop
        $fresh = $this->farmer(0.5, created: now()->subDays(3)->toDateTimeString());
        $id = $this->program();

        $rows = collect($this->getJson("/api/incentives/$id")->assertOk()->json('beneficiaries'))->keyBy('farmer');
        $this->assertSame([$small->name, $fresh->name], $rows->keys()->sort()->values()->all());
        $this->assertSame(['new_land'], $rows[$fresh->name]['flags']);
        $this->assertArrayNotHasKey('phone', $rows[$small->name]);
    }

    public function test_a_union_officer_approves_and_hands_over_only_with_the_farmers_code(): void
    {
        $mine = $this->farmer(1, union: 'Balarhat');
        $other = $this->farmer(1, union: 'Imadpur');
        $id = $this->program();
        $saao = $this->officer('union', ['upazila' => 'Mithapukur', 'union_name' => 'Balarhat']);
        Sanctum::actingAs($saao);

        $rows = $this->getJson("/api/incentives/$id")->assertOk()->json('beneficiaries');
        $this->assertSame([$mine->name], array_column($rows, 'farmer'));
        $b = IncentiveBeneficiary::where('farmer_id', $mine->id)->sole();
        $theirs = IncentiveBeneficiary::where('farmer_id', $other->id)->sole();

        // Not approved yet: no handover.
        $this->postJson("/api/incentive-beneficiaries/{$b->id}/code")->assertStatus(409);
        $this->postJson("/api/incentives/$id/decide", ['ids' => [$b->id, $theirs->id], 'decision' => 'approve'])->assertOk()->assertJsonPath('updated', 1);
        $this->assertSame('eligible', $theirs->fresh()->status);

        $this->postJson("/api/incentive-beneficiaries/{$b->id}/code")->assertOk();
        $this->assertStringContainsString('বোরো বীজ প্রণোদনা', end($this->texts));
        preg_match('/\d{6}/', end($this->texts), $m);
        $this->postJson("/api/incentive-beneficiaries/{$b->id}/distribute", ['code' => $m[0] === '123456' ? '654321' : '123456'])->assertUnprocessable();
        $this->postJson("/api/incentive-beneficiaries/{$b->id}/distribute", ['code' => $m[0]])->assertOk();
        $this->assertSame('distributed', $b->fresh()->status);
        // Handed over once only.
        $this->postJson("/api/incentive-beneficiaries/{$b->id}/code")->assertStatus(409);
        $this->assertDatabaseHas('audit_logs', ['action' => 'incentive_beneficiary.approved']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'incentive_beneficiary.distributed']);

        Sanctum::actingAs($mine);
        $this->getJson('/api/incentives')->assertOk()->assertJsonPath('entitlements.0.status', 'distributed');
    }

    public function test_only_district_officers_open_programs_and_rejections_need_a_reason(): void
    {
        $this->farmer(1);
        Sanctum::actingAs($this->officer('union', ['upazila' => 'Mithapukur', 'union_name' => 'Balarhat']));
        $this->postJson('/api/incentives', ['name_bn' => 'x', 'crop' => 'rice', 'items' => [['name_bn' => 'বীজ', 'qty' => 1, 'unit' => 'kg']]])->assertForbidden();

        $id = $this->program();
        $b = IncentiveBeneficiary::sole();
        $this->postJson("/api/incentives/$id/decide", ['ids' => [$b->id], 'decision' => 'reject'])->assertUnprocessable();
        $this->postJson("/api/incentives/$id/decide", ['ids' => [$b->id], 'decision' => 'reject', 'reason' => 'জমি অন্য কৃষকের নামে'])->assertOk();
        $csv = $this->get("/api/incentives/$id/export.csv")->assertOk()->streamedContent();
        $this->assertStringContainsString('জমি অন্য কৃষকের নামে', $csv);

        Sanctum::actingAs(User::create(['name' => 'Dhaka', 'phone' => '01899999999', 'password' => 'password', 'role' => 'officer', 'district' => 'Dhaka'])->fresh());
        $this->getJson("/api/incentives/$id")->assertForbidden();
    }
}
