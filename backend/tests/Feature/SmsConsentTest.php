<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Consent;
use App\Models\DataDeletionRequest;
use App\Models\Field;
use App\Models\Scan;
use App\Models\SmsLog;
use App\Models\User;
use App\Services\Sms\SmsNotifier;
use App\Services\Sms\SmsSegments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SmsConsentTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role = 'farmer', string $phone = '01711234567'): User
    {
        return User::create(['name' => "$role user", 'phone' => $phone, 'password' => 'password', 'role' => $role, 'district' => 'Mymensingh', 'village' => 'Char']);
    }

    private function field(User $farmer): Field
    {
        return Field::create(['farmer_id' => $farmer->id, 'created_by' => $farmer->id, 'name' => 'উত্তরের জমি', 'lat' => 24.75, 'lng' => 90.42, 'area_acres' => 1, 'district' => 'Mymensingh',
            'boundary' => ['type' => 'Polygon', 'coordinates' => [[[90.42, 24.75], [90.421, 24.75], [90.421, 24.751], [90.42, 24.75]]]]]);
    }

    private function grantSms(User $user): void
    {
        Sanctum::actingAs($user);
        $this->postJson('/api/consents', ['purpose' => 'sms', 'granted' => true])->assertOk();
    }

    public function test_segments_follow_gsm_and_bangla_unicode_limits(): void
    {
        $this->assertSame(['segments' => 1, 'unicode' => false, 'length' => 160], SmsSegments::count(str_repeat('a', 160)));
        $this->assertSame(2, SmsSegments::count(str_repeat('a', 161))['segments']);
        $this->assertSame(3, SmsSegments::count(str_repeat('a', 307))['segments'], '153 per part once split');
        $this->assertSame(1, SmsSegments::count(str_repeat('ক', 70))['segments']);
        $this->assertTrue(SmsSegments::count('ক')['unicode']);
        $this->assertSame(2, SmsSegments::count(str_repeat('ক', 71))['segments']);
        $this->assertSame(3, SmsSegments::count(str_repeat('ক', 135))['segments'], '67 per part once split');
        $this->assertSame(162, SmsSegments::count(str_repeat('a', 160).'€')['length'], 'GSM extension characters count twice');
    }

    public function test_numbers_are_masked_and_normalised(): void
    {
        $this->assertSame('017****4567', SmsNotifier::mask('01711234567'));
        $this->assertSame('8801711234567', SmsNotifier::normalise('+880 1711-234567'));
        $this->assertSame('8801711234567', SmsNotifier::normalise('01711234567'));
        $this->assertNull(SmsNotifier::normalise('0298765432'));
    }

    public function test_consent_can_be_granted_and_withdrawn_with_a_versioned_history(): void
    {
        $farmer = $this->user();
        Sanctum::actingAs($farmer);

        $list = $this->getJson('/api/consents')->assertOk()->json();
        $this->assertSame(config('agri.consent.version'), $list['version']);
        $this->assertSame(['sms', 'location', 'photo_training'], array_column($list['consents'], 'purpose'));
        $this->assertFalse($list['consents'][0]['granted']);
        $this->assertNotEmpty($list['consents'][0]['label']['bn']);

        $this->postJson('/api/consents', ['purpose' => 'sms', 'granted' => true])->assertOk()->assertJsonPath('consents.0.granted', true);
        $this->assertTrue(Consent::active($farmer->id, 'sms'));
        $this->postJson('/api/consents', ['purpose' => 'sms', 'granted' => false])->assertOk()->assertJsonPath('consents.0.granted', false);
        $this->assertFalse(Consent::active($farmer->id, 'sms'));
        $this->postJson('/api/consents', ['purpose' => 'sms', 'granted' => true])->assertOk();

        $this->assertSame(2, Consent::where('user_id', $farmer->id)->count(), 'withdrawals stamp the row; a new grant adds one');
        $this->assertTrue(AuditLog::where('action', 'like', 'consent%')->exists());
        $this->postJson('/api/consents', ['purpose' => 'marketing', 'granted' => true])->assertUnprocessable();
    }

    public function test_officer_verdict_texts_the_farmer_only_with_consent(): void
    {
        config(['services.sms.driver' => 'http', 'services.sms.preset' => 'sms_net_bd', 'services.sms.api_key' => 'test-key', 'services.sms.sender_id' => 'AgriNest']);
        Http::fake(['api.sms.net.bd/*' => Http::response(['error' => 0, 'msg' => 'Request successfully submitted', 'data' => ['request_id' => 9911]])]);
        $farmer = $this->user();
        $field = $this->field($farmer);

        // No consent yet: logged for the in-app alert list, never sent.
        $first = Scan::create(['field_id' => $field->id, 'submitted_by' => $farmer->id, 'ai' => []]);
        $first->update(['verdict' => 'watch', 'status' => 'reviewed']);
        $this->assertSame('skipped_no_consent', SmsLog::sole()->status);
        Http::assertNothingSent();

        $this->grantSms($farmer);
        $scan = Scan::create(['field_id' => $field->id, 'submitted_by' => $farmer->id, 'ai' => []]);
        $scan->update(['verdict' => 'urgent', 'status' => 'reviewed']);

        $log = SmsLog::latest('id')->first();
        $this->assertSame('sent', $log->status);
        $this->assertSame('017****4567', $log->phone_masked);
        $this->assertSame('9911', $log->provider_message_id);
        $this->assertStringContainsString('জরুরি', $log->body);
        $this->assertTrue($log->unicode);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.sms.net.bd/sendsms'
            && $r['to'] === '8801711234567' && $r['api_key'] === 'test-key' && $r['sender_id'] === 'AgriNest'
            && str_contains($r['msg'], 'উত্তরের জমি'));
        $this->assertStringNotContainsString('01711234567', json_encode(SmsLog::all()->toArray()));

        Sanctum::actingAs($farmer);
        $alerts = $this->getJson('/api/alerts')->assertOk()->json();
        $this->assertTrue($alerts['sms_enabled']);
        $this->assertCount(2, $alerts['alerts']);
        $this->assertSame(['scan_verdict', 'sent'], [$alerts['alerts'][0]['type'], $alerts['alerts'][0]['sms_status']]);
    }

    public function test_gateway_rejection_marks_the_sms_failed_without_breaking_the_action(): void
    {
        config(['services.sms.driver' => 'http', 'services.sms.preset' => 'sms_net_bd', 'services.sms.api_key' => 'bad']);
        Http::fake(['api.sms.net.bd/*' => Http::response(['error' => 405, 'msg' => 'Authorization required'])]);
        $farmer = $this->user();
        $this->grantSms($farmer);

        Scan::create(['field_id' => $this->field($farmer)->id, 'submitted_by' => $farmer->id, 'ai' => []])->update(['verdict' => 'healthy']);

        $this->assertSame('failed', SmsLog::sole()->status);
    }

    public function test_severe_weather_change_warns_once(): void
    {
        $farmer = $this->user();
        $this->grantSms($farmer);
        $field = $this->field($farmer);

        $field->forceFill(['weather_risk' => 'high'])->save();
        $field->forceFill(['weather' => ['cached' => false]])->save();
        $field->forceFill(['weather_risk' => 'medium'])->save();

        $log = SmsLog::sole();
        $this->assertSame(['weather_high', 'sent', 'log'], [$log->template, $log->status, $log->driver]);
    }

    public function test_counter_and_accept_text_the_other_side(): void
    {
        $farmer = $this->user('farmer', '01711000001');
        $buyer = User::create(['name' => 'Buyer', 'phone' => '01811000002', 'password' => 'password', 'role' => 'buyer', 'buyer_type' => 'broker', 'district' => 'Mymensingh']);
        $this->grantSms($farmer);
        $this->grantSms($buyer);

        Sanctum::actingAs($farmer);
        $listing = $this->postJson('/api/listings', ['crop' => 'rice', 'quantity_kg' => 100, 'price_per_kg' => 30])->assertCreated()->json('listing.id');
        Sanctum::actingAs($buyer);
        $offer = $this->postJson("/api/listings/$listing/bid", ['quantity_kg' => 100, 'price_per_kg' => 27])->assertCreated()->json('offer.id');
        Sanctum::actingAs($farmer);
        $this->postJson("/api/offers/$offer/counter", ['quantity_kg' => 100, 'price_per_kg' => 29])->assertOk();

        $countered = SmsLog::where('template', 'offer_countered')->sole();
        $this->assertSame($buyer->id, $countered->user_id);
        $this->assertStringContainsString('29', $countered->body);

        Sanctum::actingAs($buyer);
        $this->postJson("/api/offers/$offer/accept")->assertOk();
        $this->assertSame($farmer->id, SmsLog::where('template', 'offer_accepted')->sole()->user_id);
    }

    public function test_farmer_delete_request_anonymises_at_once_and_revokes_tokens(): void
    {
        $farmer = $this->user();
        $this->grantSms($farmer);
        $token = $farmer->createToken('app')->plainTextToken;
        $this->app['auth']->forgetGuards();

        $this->postJson('/api/me/delete-request', [], ['Authorization' => "Bearer $token"])->assertUnprocessable();
        $this->postJson('/api/me/delete-request', ['confirm' => true, 'reason' => 'leaving'], ['Authorization' => "Bearer $token"])
            ->assertStatus(202)->assertJsonPath('status', 'anonymised');

        $fresh = $farmer->fresh();
        $this->assertSame('Deleted user', $fresh->name);
        $this->assertSame("deleted-{$farmer->id}", $fresh->phone);
        $this->assertNull($fresh->village);
        $this->assertSame(0, $fresh->tokens()->count());
        $this->assertFalse(Consent::active($farmer->id, 'sms'));
        $this->assertSame('anonymised', DataDeletionRequest::sole()->status);
        $audit = AuditLog::where('action', 'user.anonymised')->sole();
        $this->assertStringNotContainsString('01711234567', json_encode($audit->changes));

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/auth/me', ['Authorization' => "Bearer $token"])->assertUnauthorized();
    }

    public function test_officer_delete_request_waits_for_review(): void
    {
        $officer = $this->user('officer', '01911000003');
        Sanctum::actingAs($officer);

        $this->postJson('/api/me/delete-request', ['confirm' => true])->assertStatus(202)->assertJsonPath('status', 'pending_review');
        $this->assertSame('officer user', $officer->fresh()->name);
    }
}
