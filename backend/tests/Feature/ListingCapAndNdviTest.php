<?php

namespace Tests\Feature;

use App\Models\CropCycle;
use App\Models\Field;
use App\Models\User;
use App\Services\Agronomy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ListingCapAndNdviTest extends TestCase
{
    use RefreshDatabase;

    private function farmer(string $phone = '01711234567'): User
    {
        return User::create(['name' => 'Rahim', 'phone' => $phone, 'password' => 'password', 'role' => 'farmer', 'district' => 'Mymensingh']);
    }

    private function field(User $farmer): Field
    {
        return Field::create(['farmer_id' => $farmer->id, 'created_by' => $farmer->id, 'name' => 'North', 'lat' => 24.75, 'lng' => 90.42, 'area_acres' => 1, 'district' => 'Mymensingh',
            'boundary' => ['type' => 'Polygon', 'coordinates' => [[[90.42, 24.75], [90.421, 24.75], [90.421, 24.751], [90.42, 24.75]]]]]);
    }

    public function test_listing_is_capped_by_the_yield_estimate_with_a_bangla_message(): void
    {
        $farmer = $this->farmer();
        $field = $this->field($farmer);
        $cycle = CropCycle::create(['field_id' => $field->id, 'crop' => 'rice', 'sown_on' => today()->subDays(60), 'expected_harvest_on' => today()->addDays(60), 'status' => 'active']);
        $cap = app(Agronomy::class)->estimateYield($field, $cycle)['high_kg'] * (1 + config('agri.listing_cap.tolerance'));
        Sanctum::actingAs($farmer);

        $tooMuch = $this->postJson('/api/listings', ['field_id' => $field->id, 'crop' => 'rice', 'quantity_kg' => ceil($cap) + 50, 'price_per_kg' => 30])
            ->assertUnprocessable()->json();
        $this->assertStringContainsString('কেজি', $tooMuch['message']);
        $this->assertStringContainsString('kg', $tooMuch['message_en']);
        $this->assertEqualsWithDelta($cap, $tooMuch['max_quantity_kg'], 1);
        $this->assertNotEmpty($tooMuch['errors']['quantity_kg']);

        // Open listings count against what is left.
        $half = floor($cap / 2);
        $this->postJson('/api/listings', ['field_id' => $field->id, 'crop' => 'rice', 'quantity_kg' => $half, 'price_per_kg' => 30])->assertCreated();
        $this->postJson('/api/listings', ['field_id' => $field->id, 'crop' => 'rice', 'quantity_kg' => $half + 10, 'price_per_kg' => 30])->assertUnprocessable();

        // Leaving field_id out does not skip the cap: it checks the farmer's total for the crop.
        $this->postJson('/api/listings', ['crop' => 'rice', 'quantity_kg' => 100000, 'price_per_kg' => 30])->assertUnprocessable();
        // A crop the land never grew is capped by what its area could yield in one season.
        $this->postJson('/api/listings', ['crop' => 'potato', 'quantity_kg' => 100000, 'price_per_kg' => 30])->assertUnprocessable();
        $this->postJson('/api/listings', ['field_id' => $field->id, 'crop' => 'potato', 'quantity_kg' => 100000, 'price_per_kg' => 30])->assertUnprocessable();
        $this->postJson('/api/listings', ['crop' => 'potato', 'quantity_kg' => 2000, 'price_per_kg' => 30])->assertCreated();

        config(['agri.listing_cap.enabled' => false]);
        $this->postJson('/api/listings', ['field_id' => $field->id, 'crop' => 'rice', 'quantity_kg' => ceil($cap) * 5, 'price_per_kg' => 30])->assertCreated();
    }

    public function test_ndvi_says_not_configured_without_credentials_and_respects_privacy(): void
    {
        config(['services.copernicus.client_id' => null, 'services.copernicus.client_secret' => null]);
        Http::fake();
        $farmer = $this->farmer();
        $field = $this->field($farmer);

        Sanctum::actingAs($farmer);
        $ndvi = $this->getJson("/api/fields/{$field->id}/ndvi")->assertOk()->json('ndvi');
        $this->assertFalse($ndvi['configured']);
        $this->assertSame([], $ndvi['observations']);
        $this->assertNotEmpty($ndvi['message']);
        $this->assertNotEmpty($ndvi['message_en']);
        Http::assertNothingSent();

        Sanctum::actingAs($this->farmer('01811234567'));
        $this->getJson("/api/fields/{$field->id}/ndvi")->assertForbidden();
    }

    public function test_ndvi_is_fetched_from_copernicus_and_served_from_storage_after(): void
    {
        Sleep::fake();
        config(['services.copernicus.client_id' => 'id', 'services.copernicus.client_secret' => 'secret']);
        Http::fake([
            'identity.dataspace.copernicus.eu/*' => Http::response(['access_token' => 'tok', 'expires_in' => 600]),
            'sh.dataspace.copernicus.eu/*' => Http::response(['data' => [
                ['interval' => ['from' => today()->subDays(20)->toDateString().'T00:00:00Z', 'to' => today()->subDays(10)->toDateString().'T00:00:00Z'],
                    'outputs' => ['ndvi' => ['bands' => ['B0' => ['stats' => ['min' => 0.21, 'max' => 0.81, 'mean' => 0.6123, 'stDev' => 0.1, 'sampleCount' => 120, 'noDataCount' => 20]]]]]],
                ['interval' => ['from' => today()->subDays(10)->toDateString().'T00:00:00Z', 'to' => today()->toDateString().'T00:00:00Z'],
                    'outputs' => ['ndvi' => ['bands' => ['B0' => ['stats' => ['mean' => 'NaN', 'sampleCount' => 120, 'noDataCount' => 120]]]]]],
            ]]),
        ]);
        $farmer = $this->farmer();
        $field = $this->field($farmer);
        Sanctum::actingAs($farmer);

        $ndvi = $this->getJson("/api/fields/{$field->id}/ndvi")->assertOk()->json('ndvi');
        $this->assertTrue($ndvi['configured']);
        $this->assertFalse($ndvi['cached']);
        $this->assertCount(1, $ndvi['observations'], 'the fully clouded interval is skipped');
        $this->assertEquals(0.6123, $ndvi['observations'][0]['mean']);
        $this->assertSame(100, $ndvi['observations'][0]['samples']);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'statistics') && $r->hasHeader('Authorization', 'Bearer tok'));

        $again = $this->getJson("/api/fields/{$field->id}/ndvi")->assertOk()->json('ndvi');
        $this->assertTrue($again['cached']);
        Http::assertSentCount(2);
    }
}
