<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Consent;
use App\Models\CropCycle;
use App\Models\Field;
use App\Models\Guidance;
use App\Models\Listing;
use App\Models\Offer;
use App\Models\PassportShare;
use App\Models\PassportView;
use App\Models\Scan;
use App\Models\User;
use App\Services\Audit;
use App\Services\Passport\ReliabilityScore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PassportTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role = 'farmer', string $phone = '01711234567', array $extra = []): User
    {
        return User::create($extra + ['name' => "$role user", 'phone' => $phone, 'password' => 'password', 'role' => $role, 'district' => 'Mymensingh', 'upazila' => 'Trishal', 'village' => 'Boira']);
    }

    private function field(User $farmer): Field
    {
        return Field::create(['farmer_id' => $farmer->id, 'created_by' => $farmer->id, 'name' => 'উত্তরের জমি', 'lat' => 24.7512345, 'lng' => 90.4212345, 'area_acres' => 1, 'district' => 'Mymensingh', 'upazila' => 'Trishal', 'village' => 'Boira',
            'boundary' => ['type' => 'Polygon', 'coordinates' => [[[90.42, 24.75], [90.421, 24.75], [90.421, 24.751], [90.42, 24.75]]]]]);
    }

    /** A farmer with one harvested season, a reviewed scan with guidance done, and a sale. */
    private function richFarmer(): User
    {
        $officer = $this->user('officer', '01711000001', ['name' => 'Officer Nasrin', 'organization' => 'DAE Mymensingh']);
        $buyer = $this->user('buyer', '01711000002');
        $farmer = $this->user('farmer', '01712345678', ['name' => 'Abir Hossain']);
        $field = $this->field($farmer);
        $cycle = CropCycle::create(['field_id' => $field->id, 'crop' => 'rice', 'sown_on' => '2025-07-10', 'expected_harvest_on' => '2025-11-15', 'status' => 'harvested', 'harvested_on' => '2025-11-15', 'actual_yield_kg' => 1300]);
        $scan = Scan::create(['field_id' => $field->id, 'crop_cycle_id' => $cycle->id, 'submitted_by' => $farmer->id, 'ai' => ['label' => 'brown_spot', 'severity' => 'medium'], 'status' => 'reviewed', 'reviewed_by' => $officer->id, 'reviewed_at' => now(), 'verdict' => 'treat']);
        Guidance::create(['field_id' => $field->id, 'officer_id' => $officer->id, 'scan_id' => $scan->id, 'title' => 'x', 'body' => 'y', 'done_at' => $scan->created_at->copy()->addDays(2)]);
        $listing = Listing::create(['farmer_id' => $farmer->id, 'field_id' => $field->id, 'crop' => 'rice', 'quantity_kg' => 900, 'price_per_kg' => 30, 'status' => 'sold']);
        Offer::create(['listing_id' => $listing->id, 'buyer_id' => $buyer->id, 'farmer_id' => $farmer->id, 'turn_user_id' => $farmer->id, 'quantity_kg' => 900, 'price_per_kg' => 30, 'status' => 'accepted']);

        return $farmer;
    }

    private function share(User $farmer, array $body = []): array
    {
        Sanctum::actingAs($farmer);

        return $this->postJson('/api/passport/shares', $body + ['purpose' => 'loan', 'scope' => 'summary', 'days' => 7, 'consent' => true])
            ->assertCreated()->json('share');
    }

    public function test_score_is_a_transparent_weighted_sum(): void
    {
        $score = app(ReliabilityScore::class)->compute([
            'has_location' => true, 'fields_mapped' => 2, 'fields_with_cycles' => 2, 'harvested' => 4, 'harvested_with_yield' => 4,
            'scans' => 4, 'has_verifier' => true, 'harvested_seasons' => 4, 'yield_ratios' => [1.0, 1.0, 1.0, 1.0],
            'guidance' => [['done' => true, 'days' => 2.0], ['done' => true, 'days' => 1.0]],
            'scans_reviewed' => 4, 'deals_completed' => 3, 'listings_withdrawn' => 0,
        ]);
        $this->assertSame(100, $score['total']);
        $this->assertCount(6, $score['components']);
        $this->assertFalse($score['is_credit_decision']);
        $this->assertSame(array_sum(config('passport.weights')), array_sum(array_column($score['components'], 'weight')));
        foreach ($score['components'] as $c) {
            $this->assertNotEmpty($c['explain']['bn']);
            $this->assertNotEmpty($c['explain']['en']);
            $this->assertNotEmpty($c['label']['bn']);
        }

        $empty = app(ReliabilityScore::class)->compute([
            'has_location' => false, 'fields_mapped' => 0, 'fields_with_cycles' => 0, 'harvested' => 0, 'harvested_with_yield' => 0,
            'scans' => 0, 'has_verifier' => false, 'harvested_seasons' => 0, 'yield_ratios' => [], 'guidance' => [],
            'scans_reviewed' => 0, 'deals_completed' => 0, 'listings_withdrawn' => 0,
        ]);
        $by = collect($empty['components'])->keyBy('id');
        $this->assertSame(0, $by['completeness']['score']);
        $this->assertSame(0, $by['history']['score']);
        $this->assertSame(50, $by['market_reliability']['score'], 'no data scores neutral');
        $this->assertFalse($by['market_reliability']['has_data']);
        // 4 neutral components × 50 × their weights (20+15+15+15 = 65) / 100 → 32.5 → 33.
        $this->assertSame(33, $empty['total']);

        // Half the guidance never done, the rest slow, and a withdrawn listing: lower but explainable.
        $mixed = app(ReliabilityScore::class)->compute([
            'has_location' => true, 'fields_mapped' => 1, 'fields_with_cycles' => 1, 'harvested' => 1, 'harvested_with_yield' => 1,
            'scans' => 2, 'has_verifier' => true, 'harvested_seasons' => 1, 'yield_ratios' => [0.8],
            'guidance' => [['done' => true, 'days' => 21.0], ['done' => false, 'days' => null]],
            'scans_reviewed' => 1, 'deals_completed' => 1, 'listings_withdrawn' => 1,
        ]);
        $m = collect($mixed['components'])->keyBy('id');
        $this->assertSame(25, $m['disease_response']['score']);
        $this->assertSame(50, $m['officer_verified']['score']);
        $this->assertSame(50, $m['market_reliability']['score']);
        $this->assertSame(25, $m['history']['score']);
        $this->assertSame(76, $m['yield_consistency']['score'], '0.6×0.8 + 0.4×0.7');
    }

    public function test_farmer_sees_their_passport_with_score_and_no_phone(): void
    {
        $farmer = $this->richFarmer();
        Sanctum::actingAs($farmer);
        $res = $this->getJson('/api/passport')->assertOk();
        $res->assertJsonPath('passport.farmer.name', 'Abir Hossain')
            ->assertJsonPath('passport.land.fields', 1)
            ->assertJsonPath('passport.land.area.decimal', 100)
            ->assertJsonPath('passport.history.harvested', 1)
            ->assertJsonPath('passport.care.guidance_done_pct', 100)
            ->assertJsonPath('passport.market.deals', 1)
            ->assertJsonPath('passport.market.total_taka', 27000)
            ->assertJsonPath('passport.score.is_credit_decision', false)
            ->assertJsonPath('passport.farmer.verified_by.officers.0.name', 'Officer Nasrin');
        $this->assertStringNotContainsString('01712345678', $res->getContent());
        $this->assertStringNotContainsString('Boira', $res->getContent());
    }

    public function test_share_records_consent_and_audit_and_public_payload_is_scoped(): void
    {
        $farmer = $this->richFarmer();
        $share = $this->share($farmer);

        $this->assertTrue(Consent::active($farmer->id, 'passport_loan'));
        $this->assertSame($share['consent_id'], Consent::where('purpose', 'passport_loan')->value('id'));
        $this->assertTrue(AuditLog::where('action', 'passport.share_created')->exists());
        $this->assertSame(48, strlen($share['token']));
        $this->assertFalse(PassportShare::where('token_hash', $share['token'])->exists(), 'the raw token is not stored in a searchable column');

        app('auth')->forgetGuards();
        $body = $this->getJson('/api/passport/v/'.$share['token'])->assertOk()
            ->assertJsonPath('verification.verified', true)
            ->assertJsonPath('is_credit_decision', false)
            ->assertJsonPath('passport.share.purpose', 'loan')
            ->assertJsonPath('passport.farmer.upazila', 'Trishal')
            ->getContent();
        $this->assertStringNotContainsString('01712345678', $body, 'no phone number');
        $this->assertStringNotContainsString('Boira', $body, 'no village');
        $this->assertStringNotContainsString('24.75', $body, 'no coordinates without map scope');
        $this->assertStringNotContainsString('boundary', $body);
        $this->assertStringNotContainsString('"lat"', $body);

        $this->getJson('/api/passport/v/'.$share['token'].'.json')->assertOk()->assertJsonPath('share.scope', 'summary');
        $this->assertSame(2, PassportView::count());
        $this->assertSame(['page', 'api'], PassportView::orderBy('id')->pluck('via')->all());
        $this->assertSame(64, strlen(PassportView::first()->ip_hash));
        $this->assertNotSame('127.0.0.1', PassportView::first()->ip_hash);

        // The farmer sees who opened it.
        Sanctum::actingAs($farmer);
        $this->getJson('/api/passport')->assertOk()->assertJsonCount(2, 'views')->assertJsonPath('shares.0.view_count', 2);
    }

    public function test_map_scope_adds_rounded_coordinates_but_still_no_phone(): void
    {
        $farmer = $this->richFarmer();
        $share = $this->share($farmer, ['scope' => 'summary_map', 'purpose' => 'insurance', 'days' => 30]);
        app('auth')->forgetGuards();
        $res = $this->getJson('/api/passport/v/'.$share['token'].'.json')->assertOk();
        $res->assertJsonPath('passport.land.plots.0.map.center.lat', 24.75123);
        $this->assertStringNotContainsString('01712345678', $res->getContent());
    }

    public function test_expired_and_revoked_links_stop_working(): void
    {
        $farmer = $this->richFarmer();
        $share = $this->share($farmer);
        $this->getJson('/api/passport/v/'.$share['token'])->assertOk();

        $this->travel(8)->days();
        $this->getJson('/api/passport/v/'.$share['token'])->assertStatus(410)->assertJsonPath('state', 'expired');
        $this->getJson('/api/passport/v/'.$share['token'].'.json')->assertStatus(410);
        $this->travelBack();

        $other = $this->share($farmer, ['purpose' => 'buyer']);
        Sanctum::actingAs($farmer);
        $this->postJson("/api/passport/shares/{$other['id']}/revoke")->assertOk()->assertJsonPath('share.state', 'revoked')->assertJsonPath('share.token', null);
        $this->getJson('/api/passport/v/'.$other['token'])->assertStatus(410)->assertJsonPath('state', 'revoked');
        $this->assertFalse(Consent::active($farmer->id, 'passport_buyer'), 'revoking withdraws the consent');
        $this->assertTrue(AuditLog::where('action', 'passport.share_revoked')->exists());
        $this->assertTrue(app(Audit::class)->verify()['ok']);

        // Withdrawing every consent (e.g. a deletion request) also ends live shares.
        $third = $this->share($farmer, ['purpose' => 'insurance']);
        Consent::where('user_id', $farmer->id)->whereNull('withdrawn_at')->get()->each->update(['withdrawn_at' => now()]);
        $this->getJson('/api/passport/v/'.$third['token'])->assertStatus(410);

        $this->getJson('/api/passport/v/'.str_repeat('a', 48))->assertNotFound();
    }

    public function test_verify_detects_tampering(): void
    {
        $farmer = $this->richFarmer();
        $share = $this->share($farmer);
        app('auth')->forgetGuards();
        $public = $this->getJson('/api/passport/v/'.$share['token'].'.json')->json();
        $hash = $public['verification']['hash'];
        $sig = $public['verification']['signature'];

        $this->postJson('/api/passport/verify', ['token' => $share['token']])->assertOk()->assertJsonPath('valid', true);
        $this->postJson('/api/passport/verify', ['passport' => $public['passport'], 'hash' => $hash, 'signature' => $sig])
            ->assertOk()->assertJsonPath('valid', true)->assertJsonPath('authentic', true)->assertJsonPath('hash', $hash);

        $tampered = $public['passport'];
        $tampered['score']['total'] = 99;
        $this->postJson('/api/passport/verify', ['passport' => $tampered, 'hash' => $hash, 'signature' => $sig])
            ->assertOk()->assertJsonPath('valid', false)->assertJsonPath('hash_matches', false);

        $tampered = $public['passport'];
        $tampered['market']['total_taka'] = 999999;
        $this->postJson('/api/passport/verify', ['passport' => $tampered, 'signature' => $sig])
            ->assertOk()->assertJsonPath('valid', false)->assertJsonPath('signature_valid', false)->assertJsonPath('issued', false);

        // A forged signature over a self-computed hash is not accepted either.
        $this->postJson('/api/passport/verify', ['passport' => $tampered, 'signature' => str_repeat('0', 64)])->assertJsonPath('valid', false);

        // Authentic but revoked: the lender is told it is no longer current.
        Sanctum::actingAs($farmer);
        $this->postJson("/api/passport/shares/{$share['id']}/revoke")->assertOk();
        $this->postJson('/api/passport/verify', ['passport' => $public['passport'], 'hash' => $hash, 'signature' => $sig])
            ->assertJsonPath('authentic', true)->assertJsonPath('valid', false)->assertJsonPath('state', 'revoked');
    }

    public function test_nobody_can_share_or_revoke_another_farmers_passport(): void
    {
        $owner = $this->richFarmer();
        $intruder = $this->user('farmer', '01799999999');
        Sanctum::actingAs($intruder);
        $this->postJson('/api/passport/shares', ['purpose' => 'loan', 'scope' => 'summary', 'days' => 7, 'consent' => true, 'farmer_id' => $owner->id])->assertForbidden();

        $agent = $this->user('agent', '01788888888');
        $owner->forceFill(['agent_id' => $agent->id])->save();
        Sanctum::actingAs($agent);
        $this->postJson('/api/passport/shares', ['purpose' => 'loan', 'scope' => 'summary', 'days' => 7, 'consent' => true, 'farmer_id' => $owner->id])->assertForbidden();
        $this->getJson('/api/passport')->assertForbidden();

        $share = $this->share($owner);
        Sanctum::actingAs($intruder);
        $this->postJson("/api/passport/shares/{$share['id']}/revoke")->assertForbidden();
        $this->assertNull(PassportShare::find($share['id'])->revoked_at);
        $this->assertSame(0, Consent::where('user_id', $intruder->id)->count());
    }

    public function test_share_needs_explicit_consent_and_valid_options(): void
    {
        $farmer = $this->richFarmer();
        Sanctum::actingAs($farmer);
        $this->postJson('/api/passport/shares', ['purpose' => 'loan', 'scope' => 'summary', 'days' => 7])->assertUnprocessable()->assertJsonValidationErrors('consent');
        $this->postJson('/api/passport/shares', ['purpose' => 'gossip', 'scope' => 'summary', 'days' => 7, 'consent' => true])->assertUnprocessable();
        $this->postJson('/api/passport/shares', ['purpose' => 'loan', 'scope' => 'everything', 'days' => 365, 'consent' => true])->assertUnprocessable();
        $this->assertSame(0, PassportShare::count());
    }

    public function test_demo_command_is_idempotent(): void
    {
        $this->seed();
        Artisan::call('agrinest:demo:passport');
        $counts = [CropCycle::count(), Scan::count(), Guidance::count(), Listing::count(), Offer::count()];
        Artisan::call('agrinest:demo:passport');
        $this->assertSame($counts, [CropCycle::count(), Scan::count(), Guidance::count(), Listing::count(), Offer::count()]);

        $abir = User::where('phone', '01700000001')->first();
        Sanctum::actingAs($abir);
        $p = $this->getJson('/api/passport')->assertOk()->json('passport');
        $this->assertGreaterThanOrEqual(7, $p['history']['harvested']);
        $this->assertGreaterThanOrEqual(60, $p['score']['total']);
        $this->assertTrue($p['demo']);
    }
}
