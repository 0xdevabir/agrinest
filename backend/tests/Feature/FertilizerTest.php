<?php

namespace Tests\Feature;

use App\Models\CropCycle;
use App\Models\Field;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** F1: fertilizer amounts come from a cited table, never from the AI, and scale with the land. */
class FertilizerTest extends TestCase
{
    use RefreshDatabase;

    private function farmerWithLand(float $acres, ?string $crop): array
    {
        $farmer = User::create(['name' => 'Rahim', 'phone' => '01711000001', 'password' => 'password', 'role' => 'farmer', 'district' => 'Rangpur'])->fresh();
        $field = Field::create(['farmer_id' => $farmer->id, 'created_by' => $farmer->id, 'name' => 'Paddy', 'lat' => 25.7, 'lng' => 89.3, 'area_acres' => $acres, 'district' => 'Rangpur',
            'boundary' => ['type' => 'Polygon', 'coordinates' => [[[89.3, 25.7], [89.301, 25.7], [89.301, 25.701], [89.3, 25.7]]]]]);
        if ($crop) {
            CropCycle::create(['field_id' => $field->id, 'crop' => $crop, 'sown_on' => today()->subDays(10), 'expected_harvest_on' => today()->addDays(100), 'status' => 'active']);
        }

        return [$farmer, $field];
    }

    public function test_boro_rice_on_one_hectare_matches_the_cited_nutrients(): void
    {
        [$farmer, $field] = $this->farmerWithLand(2.47105, 'rice');
        Sanctum::actingAs($farmer);

        $plan = $this->getJson("/api/fertilizer?field_id={$field->id}")->assertOk()->json('plan');
        $kg = collect($plan['items'])->pluck('kg', 'id')->all();

        // 120 N / 0.46, 60 P2O5 / 0.46, 40 K2O / 0.60, 10 S / 0.18, 5 Zn / 0.36
        $this->assertEqualsWithDelta(260.9, $kg['urea'], 0.2);
        $this->assertEqualsWithDelta(130.4, $kg['tsp'], 0.2);
        $this->assertEqualsWithDelta(66.7, $kg['mop'], 0.2);
        $this->assertEqualsWithDelta(55.6, $kg['gypsum'], 0.2);
        $this->assertEqualsWithDelta(13.9, $kg['zinc'], 0.2);
        $this->assertSame([15, 30, 45], array_column($plan['urea_splits'], 'days_after_transplanting'));
        $this->assertEqualsWithDelta(87.0, $plan['urea_splits'][0]['kg'], 0.2);
        $this->assertSame((int) round(260.9 * 27 + 130.4 * 27 + 66.7 * 20), $plan['estimated_tk']);
        $this->assertStringContainsString('BRRI', $plan['source']);
    }

    public function test_it_scales_with_area_and_works_without_a_field(): void
    {
        [$farmer] = $this->farmerWithLand(1, null);
        Sanctum::actingAs($farmer);

        $kg = collect($this->getJson('/api/fertilizer?acres=0.33&crop=rice&season=boro')->assertOk()->json('plan.items'))->pluck('kg', 'id');
        // One bigha (33 decimal) of Boro: about 35 kg urea.
        $this->assertEqualsWithDelta(34.8, $kg['urea'], 0.2);
    }

    public function test_crops_without_a_cited_table_get_no_numbers(): void
    {
        [$farmer, $field] = $this->farmerWithLand(1, 'potato');
        Sanctum::actingAs($farmer);

        $this->getJson("/api/fertilizer?field_id={$field->id}")->assertOk()
            ->assertJsonPath('plan', null)->assertJsonPath('crop', 'potato')
            ->assertJsonPath('supported.0.crop', 'rice');
    }

    public function test_other_farmers_land_is_not_visible(): void
    {
        [, $field] = $this->farmerWithLand(1, 'rice');
        Sanctum::actingAs(User::create(['name' => 'Other', 'phone' => '01711000002', 'password' => 'password', 'role' => 'farmer', 'district' => 'Rangpur'])->fresh());

        $this->getJson("/api/fertilizer?field_id={$field->id}")->assertNotFound();
    }
}
