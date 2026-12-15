<?php

namespace Tests\Feature;

use App\Http\Controllers\MarketController;
use App\Models\AuditLog;
use App\Models\FarmerClaim;
use App\Models\Field;
use App\Models\Listing;
use App\Models\Offer;
use App\Models\User;
use App\Services\Audit;
use App\Services\Game;
use App\Support\DemoAccounts;
use App\Support\Districts;
use App\Support\Phone;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class PlatformSecurityTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*' => Http::response(['data' => []])]);
    }

    private function user(string $role, array $extra = []): User
    {
        $this->n++;

        $demo = (bool) ($extra['is_demo'] ?? false);
        unset($extra['is_demo']);
        $user = User::create($extra + [
            'name' => "$role {$this->n}", 'phone' => sprintf('0181%07d', $this->n), 'password' => 'correct-horse',
            'role' => $role, 'district' => 'Mymensingh',
        ]);
        // is_demo is never mass-assignable: only the seeder and the secure step set it.
        if ($demo) {
            $user->forceFill(['is_demo' => true])->save();
        }

        return $user->fresh();
    }

    // ---- Demo safety -------------------------------------------------------

    public function test_demo_login_is_off_by_default(): void
    {
        $this->user('farmer', ['is_demo' => true]);

        $this->getJson('/api/auth/config')->assertOk()->assertExactJson(['demo' => false, 'demo_roles' => []]);
        $this->postJson('/api/auth/demo/farmer')->assertNotFound();
    }

    public function test_demo_login_signs_in_the_demo_account_when_enabled(): void
    {
        config(['demo.login' => true]);
        $this->user('farmer');
        $demo = $this->user('farmer', ['is_demo' => true]);

        $this->getJson('/api/auth/config')->assertOk()->assertJson(['demo' => true]);
        $res = $this->postJson('/api/auth/demo/farmer')->assertOk()->assertJson(['demo' => true, 'user' => ['id' => $demo->id]]);
        $this->assertNotEmpty($res->json('token'));
        $this->postJson('/api/auth/demo/root')->assertNotFound();
        $this->postJson('/api/auth/demo/agent')->assertNotFound();
        $this->assertSame(1, AuditLog::where('action', 'auth.demo_login')->count());
    }

    public function test_seeded_demo_accounts_never_have_a_known_password(): void
    {
        $this->seed(DatabaseSeeder::class);

        $users = User::whereIn('phone', DemoAccounts::phones())->get();
        $this->assertNotEmpty($users);
        foreach ($users as $user) {
            $this->assertTrue((bool) $user->is_demo);
            $this->assertFalse(Hash::check('password', $user->password));
        }
        $this->postJson('/api/auth/login', ['phone' => '01700000001', 'password' => 'password'])->assertStatus(422);
    }

    public function test_securing_demo_accounts_rotates_an_old_known_password_and_audits_it(): void
    {
        $old = User::create(['name' => 'Old demo', 'phone' => '01700000001', 'password' => 'password', 'role' => 'farmer', 'district' => 'Mymensingh']);

        $this->assertSame(1, DemoAccounts::secure(app(Audit::class)));
        $this->assertFalse(Hash::check('password', $old->fresh()->password));
        $this->assertSame(1, AuditLog::where('action', 'user.demo_secured')->count());
    }

    // ---- Districts, phone, password ---------------------------------------

    public function test_districts_endpoint_lists_all_64_in_8_divisions(): void
    {
        $divisions = $this->getJson('/api/districts')->assertOk()->json('divisions');

        $this->assertCount(8, $divisions);
        $this->assertSame(64, collect($divisions)->sum(fn ($d) => count($d['districts'])));
        $this->assertCount(64, Districts::names());
    }

    public function test_district_and_phone_are_normalised_on_registration(): void
    {
        $res = $this->postJson('/api/auth/register', [
            'name' => 'Karim', 'phone' => '+880 1712-345678', 'password' => 'longenough', 'role' => 'farmer', 'district' => 'jessore',
        ])->assertCreated();

        $this->assertSame('01712345678', $res->json('user.phone'));
        $this->assertSame('Jashore', User::where('phone', '01712345678')->value('district'));
        $this->assertNotNull($res->json('expires_at'));
        $this->assertSame('Jashore', Districts::normalize('যশোর'));
        $this->assertSame('Chattogram', Districts::normalize('Chittagong District'));
        $this->assertSame('01912345678', Phone::normalize('008801912345678'));
    }

    public function test_registration_rejects_bad_district_phone_and_short_password(): void
    {
        $this->postJson('/api/auth/register', [
            'name' => 'X', 'phone' => '01212345678', 'password' => 'short', 'role' => 'farmer', 'district' => 'Atlantis',
        ])->assertStatus(422)->assertJsonValidationErrors(['phone', 'password', 'district']);
    }

    public function test_errors_are_bangla_by_default_and_english_on_request(): void
    {
        $bn = $this->postJson('/api/auth/login', ['phone' => '01712345678', 'password' => 'whatever1'])->json('errors.phone.0');
        $en = $this->postJson('/api/auth/login', ['phone' => '01712345678', 'password' => 'whatever1'], ['X-Locale' => 'en'])->json('errors.phone.0');

        $this->assertSame(__('agrinest.auth.failed', [], 'bn'), $bn);
        $this->assertSame('Wrong mobile number or password.', $en);
        $this->assertNotSame($bn, $en);
    }

    // ---- Auth hardening ----------------------------------------------------

    public function test_login_is_throttled_per_phone(): void
    {
        $user = $this->user('farmer');

        foreach (range(1, 5) as $i) {
            $this->postJson('/api/auth/login', ['phone' => $user->phone, 'password' => "wrong-$i"])->assertStatus(422);
        }
        $this->postJson('/api/auth/login', ['phone' => $user->phone, 'password' => 'correct-horse'])->assertStatus(429);
        $this->assertGreaterThan(0, AuditLog::where('action', 'auth.login_throttled')->count());
    }

    public function test_tokens_expire_and_slide_forward_on_use(): void
    {
        $user = $this->user('farmer');
        $res = $this->postJson('/api/auth/login', ['phone' => $user->phone, 'password' => 'correct-horse'])->assertOk();
        $token = PersonalAccessToken::findToken($res->json('token'));
        $this->assertTrue($token->expires_at->between(now()->addDays(29), now()->addDays(31)));

        $token->forceFill(['expires_at' => now()->addDays(2)])->save();
        $this->withToken($res->json('token'))->getJson('/api/auth/me')->assertOk();
        $this->assertTrue($token->fresh()->expires_at->gt(now()->addDays(29)));

        $token->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->app['auth']->forgetGuards();
        $this->withToken($res->json('token'))->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_security_headers_are_sent(): void
    {
        $this->getJson('/api/health')->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    }

    // ---- Market concurrency ------------------------------------------------

    private function listingWithBid(float $stock = 100, float $bid = 40): array
    {
        $farmer = $this->user('farmer');
        $buyer = $this->user('buyer', ['buyer_type' => 'broker']);
        $listing = Listing::create(['farmer_id' => $farmer->id, 'crop' => 'rice', 'quantity_kg' => $stock, 'price_per_kg' => 30, 'district' => 'Mymensingh']);
        $offer = Offer::create([
            'listing_id' => $listing->id, 'buyer_id' => $buyer->id, 'farmer_id' => $farmer->id, 'turn_user_id' => $farmer->id,
            'quantity_kg' => $bid, 'price_per_kg' => 30, 'status' => 'pending',
        ]);

        return [$farmer, $buyer, $listing, $offer];
    }

    public function test_double_accept_with_a_stale_offer_sells_once(): void
    {
        [$farmer, , $listing, $offer] = $this->listingWithBid();
        $stale = Offer::findOrFail($offer->id); // loaded before the first accept, like a racing request
        $request = Request::create('/', 'POST');
        $request->setUserResolver(fn () => $farmer);

        Sanctum::actingAs($farmer);
        $this->postJson("/api/offers/{$offer->id}/accept")->assertOk();

        try {
            app(MarketController::class)->accept($request, $stale, app(Game::class));
            $this->fail('A second accept must be refused.');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
        $this->assertEquals(60, $listing->fresh()->quantity_kg);
        $this->assertSame(1, AuditLog::where('action', 'offer.accepted')->count());
    }

    public function test_duplicate_pending_bid_is_refused_by_controller_and_index(): void
    {
        [, $buyer, $listing] = $this->listingWithBid();

        Sanctum::actingAs($buyer);
        $this->postJson("/api/listings/{$listing->id}/bid", ['quantity_kg' => 10, 'price_per_kg' => 29])->assertConflict();

        $this->expectException(UniqueConstraintViolationException::class);
        Offer::create([
            'listing_id' => $listing->id, 'buyer_id' => $buyer->id, 'farmer_id' => $listing->farmer_id, 'turn_user_id' => $listing->farmer_id,
            'quantity_kg' => 5, 'price_per_kg' => 30, 'status' => 'pending',
        ]);
    }

    public function test_closing_rejects_every_pending_offer_with_an_audit_row_and_cannot_repeat(): void
    {
        [$farmer, , $listing] = $this->listingWithBid();
        $other = $this->user('buyer', ['buyer_type' => 'company']);
        Offer::create([
            'listing_id' => $listing->id, 'buyer_id' => $other->id, 'farmer_id' => $farmer->id, 'turn_user_id' => $farmer->id,
            'quantity_kg' => 20, 'price_per_kg' => 31, 'status' => 'pending',
        ]);

        Sanctum::actingAs($farmer);
        $this->postJson("/api/listings/{$listing->id}/close")->assertOk();
        $this->postJson("/api/listings/{$listing->id}/close")->assertConflict();

        $this->assertSame(0, Offer::where('status', 'pending')->count());
        $this->assertSame(2, AuditLog::where('action', 'offer.rejected')->count());
    }

    // ---- Agent claims ------------------------------------------------------

    public function test_agent_claim_needs_the_farmers_approval(): void
    {
        $agent = $this->user('agent');
        $farmer = $this->user('farmer');

        Sanctum::actingAs($agent);
        $res = $this->postJson('/api/agent/farmers', ['name' => 'Whoever', 'phone' => $farmer->phone])
            ->assertStatus(202)->assertJson(['pending' => true, 'linked' => false]);
        $this->assertNull($farmer->fresh()->agent_id);
        $this->assertArrayNotHasKey('phone', $res->json('farmer'));
        $this->postJson('/api/agent/farmers', ['name' => 'Whoever', 'phone' => $farmer->phone])->assertStatus(202);
        $this->assertSame(1, FarmerClaim::count());

        Sanctum::actingAs($farmer);
        $claimId = $this->getJson('/api/claims')->assertOk()->json('claims.0.id');
        $this->getJson('/api/dashboard/farm')->assertOk()->assertJsonPath('claims.0.id', $claimId);
        $this->postJson("/api/claims/$claimId/approve")->assertOk()->assertJsonPath('agent_id', $agent->id);
        $this->postJson("/api/claims/$claimId/decline")->assertConflict();

        $this->assertSame($agent->id, $farmer->fresh()->agent_id);
        $this->assertSame(1, AuditLog::where('action', 'farmer_claim.approved')->count());
    }

    public function test_farmer_can_decline_and_others_cannot_decide(): void
    {
        $agent = $this->user('agent');
        $farmer = $this->user('farmer');
        $claim = FarmerClaim::create(['agent_id' => $agent->id, 'farmer_id' => $farmer->id, 'status' => 'pending']);

        Sanctum::actingAs($agent);
        $this->postJson("/api/claims/{$claim->id}/approve")->assertForbidden();

        Sanctum::actingAs($farmer);
        $this->postJson("/api/claims/{$claim->id}/decline")->assertOk();
        $this->assertNull($farmer->fresh()->agent_id);
        $this->assertSame(1, AuditLog::where('action', 'farmer_claim.declined')->count());
    }

    public function test_agent_cannot_claim_another_agents_farmer_or_a_non_farmer(): void
    {
        $agent = $this->user('agent');
        $owner = $this->user('agent');
        $taken = $this->user('farmer', ['agent_id' => $owner->id]);
        $buyer = $this->user('buyer', ['buyer_type' => 'broker']);

        Sanctum::actingAs($agent);
        $this->postJson('/api/agent/farmers', ['name' => 'x', 'phone' => $taken->phone])->assertConflict();
        $this->postJson('/api/agent/farmers', ['name' => 'x', 'phone' => $buyer->phone])->assertConflict();
        $this->postJson('/api/agent/farmers', ['name' => 'New', 'phone' => '+8801999000111'])->assertCreated()
            ->assertJsonPath('farmer.phone', '01999000111');
    }

    // ---- Pagination --------------------------------------------------------

    public function test_officer_dashboard_pages_on_request_and_keeps_district_stats(): void
    {
        $officer = $this->user('officer');
        $farmer = $this->user('farmer');
        foreach (range(1, 3) as $i) {
            Field::create([
                'farmer_id' => $farmer->id, 'created_by' => $farmer->id, 'name' => "Plot $i", 'district' => 'Mymensingh', 'area_acres' => 1,
                'boundary' => ['type' => 'Polygon', 'coordinates' => [[[90.419, 24.749], [90.4228, 24.7492], [90.423, 24.7468], [90.419, 24.749]]]],
                'lat' => 24.748, 'lng' => 90.421,
            ]);
        }

        Sanctum::actingAs($officer);
        $this->getJson('/api/dashboard/officer')->assertOk()->assertJsonCount(3, 'fields')->assertJsonPath('meta.total', 3);
        $this->getJson('/api/dashboard/officer?per_page=2&page=2')->assertOk()
            ->assertJsonCount(1, 'fields')->assertJsonPath('meta.pages', 2)->assertJsonPath('stats.lands', 3);
    }

    public function test_national_officer_list_is_paged_and_masks_phones_for_a_demo_admin(): void
    {
        $real = $this->user('officer');
        $this->user('officer', ['is_demo' => true]);
        $admin = $this->user('admin', ['district' => null, 'is_demo' => true]);

        Sanctum::actingAs($admin);
        $data = $this->getJson('/api/dashboard/national?per_page=1')->assertOk()->json();

        $this->assertCount(1, $data['officers']);
        $this->assertSame(2, $data['officers_meta']['total']);
        $this->assertSame(2, $data['totals']['officers']);
        $all = $this->getJson('/api/dashboard/national')->json('officers');
        $this->assertNull(collect($all)->firstWhere('id', $real->id)['phone']);
    }
}
