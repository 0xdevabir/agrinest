<?php

namespace Tests\Feature;

use App\Models\CropCycle;
use App\Models\Field;
use App\Models\Listing;
use App\Models\Offer;
use App\Models\User;
use App\Services\Passport\PassportBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** F2: costs and income per crop cycle, profit per bigha, and market deals counted as verified income. */
class FarmLedgerTest extends TestCase
{
    use RefreshDatabase;

    private User $farmer;

    private CropCycle $cycle;

    protected function setUp(): void
    {
        parent::setUp();
        $this->farmer = User::create(['name' => 'Rahim', 'phone' => '01711000001', 'password' => 'password', 'role' => 'farmer', 'district' => 'Rangpur'])->fresh();
        // 0.66 acres = 2 bigha
        $field = Field::create(['farmer_id' => $this->farmer->id, 'created_by' => $this->farmer->id, 'name' => 'Paddy', 'lat' => 25.7, 'lng' => 89.3, 'area_acres' => 0.66, 'district' => 'Rangpur',
            'boundary' => ['type' => 'Polygon', 'coordinates' => [[[89.3, 25.7], [89.301, 25.7], [89.301, 25.701], [89.3, 25.7]]]]]);
        $this->cycle = CropCycle::create(['field_id' => $field->id, 'crop' => 'rice', 'sown_on' => today()->subDays(100), 'expected_harvest_on' => today()->addDays(20), 'status' => 'active']);
    }

    public function test_profit_per_bigha_counts_typed_costs_and_market_deals(): void
    {
        Sanctum::actingAs($this->farmer);
        foreach ([['seed', 2000], ['fertilizer', 5000], ['labour', 9000]] as [$category, $tk]) {
            $this->postJson('/api/ledger', ['crop_cycle_id' => $this->cycle->id, 'kind' => 'cost', 'category' => $category, 'amount_tk' => $tk])->assertCreated();
        }
        $this->postJson('/api/ledger', ['crop_cycle_id' => $this->cycle->id, 'kind' => 'income', 'category' => 'by_product', 'amount_tk' => 1000, 'note' => 'খড় বিক্রি'])->assertCreated();
        $buyer = User::create(['name' => 'Buyer', 'phone' => '01711000009', 'password' => 'password', 'role' => 'buyer', 'buyer_type' => 'broker'])->fresh();
        $listing = Listing::create(['farmer_id' => $this->farmer->id, 'field_id' => $this->cycle->field_id, 'crop' => 'rice', 'quantity_kg' => 1000, 'price_per_kg' => 30, 'district' => 'Rangpur', 'status' => 'sold']);
        Offer::create(['listing_id' => $listing->id, 'buyer_id' => $buyer->id, 'farmer_id' => $this->farmer->id, 'turn_user_id' => $this->farmer->id, 'quantity_kg' => 800, 'price_per_kg' => 30, 'status' => 'accepted']);

        $row = $this->getJson('/api/ledger')->assertOk()->json('cycles.0');
        $this->assertSame(16000, (int) $row['cost_tk']);
        $this->assertSame(25000, (int) $row['income_tk']);       // 1000 straw + 800 kg × 30
        $this->assertSame(24000, (int) $row['market_income_tk']);
        $this->assertSame(9000, (int) $row['profit_tk']);
        $this->assertSame(4500, $row['profit_per_bigha_tk']);
        $this->assertEquals(5000, $row['costs_by_category']['fertilizer']);

        $ledger = app(PassportBuilder::class)->build($this->farmer)['ledger'];
        $this->assertSame(['cycles_recorded' => 1, 'cost_tk' => 16000, 'income_tk' => 25000, 'verified_income_tk' => 24000, 'profit_tk' => 9000], array_intersect_key($ledger, array_flip(['cycles_recorded', 'cost_tk', 'income_tk', 'verified_income_tk', 'profit_tk'])));
    }

    public function test_entries_are_private_to_the_farmer_and_their_agent(): void
    {
        $agent = User::create(['name' => 'Agent', 'phone' => '01711000002', 'password' => 'password', 'role' => 'agent', 'district' => 'Rangpur'])->fresh();
        $this->farmer->forceFill(['agent_id' => $agent->id])->save();
        Sanctum::actingAs($agent);
        $this->postJson("/api/ledger?farmer_id={$this->farmer->id}", ['crop_cycle_id' => $this->cycle->id, 'kind' => 'cost', 'category' => 'seed', 'amount_tk' => 500])->assertCreated();

        $other = User::create(['name' => 'Other', 'phone' => '01711000003', 'password' => 'password', 'role' => 'farmer', 'district' => 'Rangpur'])->fresh();
        Sanctum::actingAs($other);
        $this->postJson('/api/ledger', ['crop_cycle_id' => $this->cycle->id, 'kind' => 'cost', 'category' => 'seed', 'amount_tk' => 500])->assertNotFound();
        $this->getJson('/api/ledger')->assertOk()->assertJsonCount(0, 'cycles');
        $this->deleteJson('/api/ledger/1')->assertNotFound();
        Sanctum::actingAs(User::create(['name' => 'Off', 'phone' => '01711000004', 'password' => 'password', 'role' => 'officer', 'district' => 'Rangpur'])->fresh());
        $this->getJson('/api/ledger')->assertForbidden();
    }

    public function test_bad_categories_and_future_dates_are_refused(): void
    {
        Sanctum::actingAs($this->farmer);
        $this->postJson('/api/ledger', ['crop_cycle_id' => $this->cycle->id, 'kind' => 'income', 'category' => 'seed', 'amount_tk' => 5])->assertUnprocessable();
        $this->postJson('/api/ledger', ['crop_cycle_id' => $this->cycle->id, 'kind' => 'cost', 'category' => 'seed', 'amount_tk' => 5, 'spent_on' => today()->addDay()->toDateString()])->assertUnprocessable();
    }
}
