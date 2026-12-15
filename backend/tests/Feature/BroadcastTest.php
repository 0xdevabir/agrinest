<?php

namespace Tests\Feature;

use App\Models\Consent;
use App\Models\CropCycle;
use App\Models\Field;
use App\Models\SmsLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** G3: officer advisories reach the right farmers in their own area, as alerts and (with consent) SMS. */
class BroadcastTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private function farmer(string $union, string $crop, string $district = 'Rangpur', bool $sms = false): User
    {
        $this->n++;
        $farmer = User::create(['name' => "F{$this->n}", 'phone' => sprintf('0171100%04d', $this->n), 'password' => 'password', 'role' => 'farmer', 'district' => $district, 'upazila' => 'Mithapukur', 'union_name' => $union])->fresh();
        $field = Field::create(['farmer_id' => $farmer->id, 'created_by' => $farmer->id, 'name' => "L{$this->n}", 'lat' => 25.7, 'lng' => 89.3, 'area_acres' => 1, 'district' => $district, 'upazila' => 'Mithapukur', 'union_name' => $union,
            'boundary' => ['type' => 'Polygon', 'coordinates' => [[[89.3, 25.7], [89.301, 25.7], [89.301, 25.701], [89.3, 25.7]]]]]);
        CropCycle::create(['field_id' => $field->id, 'crop' => $crop, 'sown_on' => today()->subDays(20), 'expected_harvest_on' => today()->addDays(90), 'status' => 'active']);
        if ($sms) {
            Consent::create(['user_id' => $farmer->id, 'purpose' => 'sms', 'version' => 1, 'granted_at' => now()]);
        }

        return $farmer;
    }

    private function officer(array $extra = []): User
    {
        return User::create($extra + ['name' => 'Officer', 'phone' => '01800000001', 'password' => 'password', 'role' => 'officer', 'district' => 'Rangpur', 'officer_level' => 'district'])->fresh();
    }

    public function test_an_upazila_officer_reaches_rice_farmers_in_their_area_only(): void
    {
        $a = $this->farmer('Balarhat', 'rice', sms: true);
        $b = $this->farmer('Imadpur', 'rice');
        $this->farmer('Balarhat', 'potato');
        $this->farmer('Balarhat', 'rice', 'Dinajpur');
        Sanctum::actingAs($this->officer(['officer_level' => 'upazila', 'upazila' => 'Mithapukur']));

        $this->postJson('/api/broadcasts/preview', ['crop' => 'rice'])->assertOk()->assertExactJson(['recipients' => 2]);
        $this->postJson('/api/broadcasts/preview', ['crop' => 'rice', 'union' => 'balarhat union'])->assertOk()->assertJsonPath('recipients', 1);

        $this->postJson('/api/broadcasts', ['crop' => 'rice', 'body' => 'সদরে বোরো ধানে বাদামি গাছফড়িং দেখা যাচ্ছে। গোড়া দেখুন।'])->assertCreated()->assertJsonPath('broadcast.recipients', 2)->assertJsonPath('broadcast.status', 'sending');

        $logs = SmsLog::where('template', 'like', 'broadcast_%')->get()->keyBy('user_id');
        $this->assertSame([$a->id, $b->id], $logs->keys()->sort()->values()->all());
        $this->assertSame('sent', $logs[$a->id]->status);                // consented: texted
        $this->assertSame('skipped_no_consent', $logs[$b->id]->status);  // still an in-app alert
        $this->assertStringContainsString('বাদামি গাছফড়িং', $logs[$b->id]->body);
        Sanctum::actingAs($b);
        $this->getJson('/api/alerts')->assertOk()->assertJsonPath('alerts.0.type', $logs[$b->id]->template);
        $this->assertDatabaseHas('audit_logs', ['action' => 'broadcast.created']);
    }

    public function test_only_officers_send_and_each_has_a_daily_limit(): void
    {
        $farmer = $this->farmer('Balarhat', 'rice');
        Sanctum::actingAs($farmer);
        $this->postJson('/api/broadcasts', ['body' => 'Hello farmers, check your fields.'])->assertForbidden();

        Sanctum::actingAs($this->officer());
        foreach (range(1, 5) as $_) {
            $this->postJson('/api/broadcasts', ['body' => 'Check your fields for blast today.'])->assertCreated();
        }
        $this->postJson('/api/broadcasts', ['body' => 'Check your fields for blast today.'])->assertStatus(429);
        $this->getJson('/api/broadcasts')->assertOk()->assertJsonPath('left_today', 0)->assertJsonCount(5, 'broadcasts');
        // Re-running a sent broadcast never texts anyone twice.
        $this->assertSame(5, SmsLog::where('user_id', $farmer->id)->count());
    }

    public function test_an_empty_audience_is_refused(): void
    {
        Sanctum::actingAs($this->officer());
        $this->postJson('/api/broadcasts', ['crop' => 'jute', 'body' => 'Check your fields for blast today.'])->assertUnprocessable();
    }
}
