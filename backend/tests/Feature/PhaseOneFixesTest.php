<?php

namespace Tests\Feature;

use App\Jobs\AnalyzeScan;
use App\Models\BuyPost;
use App\Models\CropCycle;
use App\Models\Field;
use App\Models\Scan;
use App\Models\ScanPhoto;
use App\Models\User;
use App\Services\CropGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Regression tests for the December audit: idempotent and async scans, private scan photos,
 * officer-only map colour, severity-first review queue, listing cap after sales, and no
 * self-registered government buyers.
 */
class PhaseOneFixesTest extends TestCase
{
    use RefreshDatabase;

    private int $phone = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');
        // Nova refuses the key, so Crop Guard uses its colour check.
        Http::fake(['*' => Http::response(['error' => ['code' => 'invalid_api_key']], 401)]);
    }

    private function user(string $role, array $extra = []): User
    {
        $this->phone++;

        return User::create($extra + ['name' => "$role {$this->phone}", 'phone' => sprintf('0171%07d', $this->phone), 'password' => 'password', 'role' => $role, 'district' => 'Mymensingh']);
    }

    private function field(User $farmer, float $acres = 1): Field
    {
        return Field::create(['farmer_id' => $farmer->id, 'created_by' => $farmer->id, 'name' => 'North', 'lat' => 24.75, 'lng' => 90.42, 'area_acres' => $acres, 'district' => 'Mymensingh',
            'boundary' => ['type' => 'Polygon', 'coordinates' => [[[90.42, 24.75], [90.421, 24.75], [90.421, 24.751], [90.42, 24.75]]]]]);
    }

    private function sendScan(Field $field, ?string $key = null)
    {
        $headers = ['Accept' => 'application/json'] + ($key ? ['Idempotency-Key' => $key] : []);

        return $this->post("/api/fields/{$field->id}/scans", ['photos' => [UploadedFile::fake()->image('leaf.jpg', 60, 60)]], $headers);
    }

    public function test_a_retried_upload_with_the_same_key_is_stored_once(): void
    {
        $farmer = $this->user('farmer');
        $field = $this->field($farmer);
        Sanctum::actingAs($farmer);

        $first = $this->sendScan($field, 'key-0000-aaaa')->assertCreated()->json('scan.id');
        $this->sendScan($field, 'key-0000-aaaa')->assertOk()->assertJsonPath('scan.id', $first)->assertJsonPath('replayed', true);
        $this->assertSame(1, Scan::count());
        $this->assertSame(1, ScanPhoto::count());

        // Another key is another scan; the same key on other land is refused.
        $this->sendScan($field, 'key-0000-bbbb')->assertCreated();
        $other = $this->field($farmer);
        $this->sendScan($other, 'key-0000-aaaa')->assertConflict();
        $this->assertSame(2, Scan::count());
    }

    public function test_the_upload_answers_before_the_ai_and_the_job_fills_it_in(): void
    {
        Queue::fake();
        $farmer = $this->user('farmer');
        $field = $this->field($farmer);
        Sanctum::actingAs($farmer);

        $scan = $this->sendScan($field)->assertCreated()->assertJsonPath('scan.status', 'analyzing')->assertJsonPath('scan.ai', null)->json('scan');
        Queue::assertPushed(AnalyzeScan::class, fn ($job) => $job->scanId === $scan['id']);
        $this->getJson("/api/scans/{$scan['id']}")->assertOk()->assertJsonPath('scan.status', 'analyzing');

        // Not in the officer's queue until the AI has looked.
        Sanctum::actingAs($this->user('officer'));
        $this->getJson('/api/scans/queue')->assertOk()->assertJsonCount(0, 'scans');

        app()->call([new AnalyzeScan($scan['id']), 'handle']);
        $this->getJson("/api/scans/{$scan['id']}")->assertOk()->assertJsonPath('scan.status', 'pending')->assertJsonPath('scan.ai.source', 'color-rules');
        $this->getJson('/api/scans/queue')->assertOk()->assertJsonCount(1, 'scans');

        // Someone else's land: no polling access.
        Sanctum::actingAs($this->user('farmer'));
        $this->getJson("/api/scans/{$scan['id']}")->assertForbidden();
    }

    public function test_a_failing_ai_job_still_hands_the_scan_to_the_officer(): void
    {
        Queue::fake();
        $farmer = $this->user('farmer');
        $field = $this->field($farmer);
        Sanctum::actingAs($farmer);
        $id = $this->sendScan($field)->json('scan.id');

        (new AnalyzeScan($id))->failed(new \RuntimeException('worker died'));
        $scan = Scan::find($id);
        $this->assertSame('pending', $scan->status);
        $this->assertSame('color-rules', $scan->ai['source']);
    }

    public function test_an_officer_verdict_given_while_the_ai_runs_is_not_overwritten(): void
    {
        Queue::fake();
        $farmer = $this->user('farmer');
        $field = $this->field($farmer);
        Sanctum::actingAs($farmer);
        $id = $this->sendScan($field)->json('scan.id');

        Sanctum::actingAs($this->user('officer'));
        $this->postJson("/api/scans/$id/review", ['verdict' => 'treat', 'title' => 'Check', 'body' => 'Look'])->assertOk();
        app()->call([new AnalyzeScan($id), 'handle']);

        $this->assertSame('reviewed', Scan::find($id)->status);
        $this->assertSame('treat', $field->fresh()->health_status);
        $this->postJson("/api/scans/$id/review", ['verdict' => 'watch', 'title' => 'x', 'body' => 'y'])
            ->assertConflict()->assertJsonPath('message', 'এই স্ক্যান আগেই যাচাই করা হয়েছে।');
    }

    public function test_scan_photos_are_private_and_served_only_through_signed_links(): void
    {
        $farmer = $this->user('farmer');
        $field = $this->field($farmer);
        Sanctum::actingAs($farmer);
        $url = $this->sendScan($field)->assertCreated()->json('scan.photos.0');

        $photo = ScanPhoto::firstOrFail();
        Storage::disk('local')->assertExists($photo->path);
        Storage::disk('public')->assertMissing($photo->path);
        $this->assertStringStartsWith("/api/scans/{$photo->scan_id}/photos/{$photo->id}?", $url);
        $this->assertStringContainsString('signature=', $url);

        $this->get($url)->assertOk();
        $this->get("/api/scans/{$photo->scan_id}/photos/{$photo->id}")->assertForbidden();
        $this->get(str_replace('signature=', 'signature=0', $url))->assertForbidden();
    }

    public function test_old_public_photos_are_moved_to_private_storage(): void
    {
        $farmer = $this->user('farmer');
        $field = $this->field($farmer);
        $scan = Scan::create(['field_id' => $field->id, 'submitted_by' => $farmer->id, 'ai' => ['severity' => 'low'], 'status' => 'pending']);
        Storage::disk('public')->put("scans/{$field->id}/old.jpg", UploadedFile::fake()->image('old.jpg', 40, 40)->getContent());
        $photo = $scan->photos()->create(['path' => "scans/{$field->id}/old.jpg"]);

        $this->artisan('agrinest:scans:privatize')->assertSuccessful();

        $photo->refresh();
        $this->assertNotSame("scans/{$field->id}/old.jpg", $photo->path);
        Storage::disk('local')->assertExists($photo->path);
        Storage::disk('public')->assertMissing("scans/{$field->id}/old.jpg");
    }

    public function test_deleting_land_deletes_its_scan_photo_files(): void
    {
        $farmer = $this->user('farmer');
        $field = $this->field($farmer);
        Sanctum::actingAs($farmer);
        $this->sendScan($field)->assertCreated();
        $path = ScanPhoto::firstOrFail()->path;

        $this->deleteJson("/api/fields/{$field->id}")->assertOk();
        Storage::disk('local')->assertMissing($path);
    }

    public function test_the_ai_first_look_does_not_colour_the_map_only_the_officer_does(): void
    {
        $farmer = $this->user('farmer');
        $field = $this->field($farmer);
        Sanctum::actingAs($farmer);
        $id = $this->sendScan($field)->assertCreated()->json('scan.id');

        $field->refresh();
        $this->assertContains($field->health_status, [null, 'unknown']);
        $this->assertNotNull($field->last_scan_at);

        Sanctum::actingAs($this->user('officer'));
        $this->postJson("/api/scans/$id/review", ['verdict' => 'urgent', 'title' => 'Visit', 'body' => 'Soon'])->assertOk();
        $this->assertSame('urgent', $field->fresh()->health_status);
    }

    public function test_the_review_queue_puts_severe_scans_first_even_behind_a_long_backlog(): void
    {
        $farmer = $this->user('farmer');
        $field = $this->field($farmer);
        foreach (range(1, 105) as $i) {
            Scan::create(['field_id' => $field->id, 'submitted_by' => $farmer->id, 'ai' => ['severity' => 'low'], 'status' => 'pending'])
                ->forceFill(['created_at' => now()->subDays(10)->addMinutes($i)])->save();
        }
        $severe = Scan::create(['field_id' => $field->id, 'submitted_by' => $farmer->id, 'ai' => ['severity' => 'high'], 'status' => 'pending']);

        Sanctum::actingAs($this->user('officer'));
        $this->getJson('/api/scans/queue')->assertOk()->assertJsonCount(100, 'scans')->assertJsonPath('scans.0.id', $severe->id);
    }

    public function test_sold_produce_still_counts_against_the_listing_cap(): void
    {
        $farmer = $this->user('farmer');
        $field = $this->field($farmer);
        CropCycle::create(['field_id' => $field->id, 'crop' => 'rice', 'sown_on' => today()->subDays(130), 'expected_harvest_on' => today(), 'status' => 'harvested', 'actual_yield_kg' => 1000, 'harvested_on' => today()]);
        $buyer = $this->user('buyer', ['buyer_type' => 'broker']);

        Sanctum::actingAs($farmer);
        $listing = $this->postJson('/api/listings', ['field_id' => $field->id, 'crop' => 'rice', 'quantity_kg' => 1000, 'price_per_kg' => 30])->assertCreated()->json('listing.id');
        Sanctum::actingAs($buyer);
        $offer = $this->postJson("/api/listings/$listing/bid", ['quantity_kg' => 1000, 'price_per_kg' => 30])->assertCreated()->json('offer.id');
        Sanctum::actingAs($farmer);
        $this->postJson("/api/offers/$offer/accept")->assertOk();

        // 1000 kg harvested, 1000 kg sold: only the 20% tolerance is left.
        $this->postJson('/api/listings', ['field_id' => $field->id, 'crop' => 'rice', 'quantity_kg' => 1000, 'price_per_kg' => 30])
            ->assertUnprocessable()->assertJsonPath('max_quantity_kg', 200);
        $this->postJson('/api/listings', ['crop' => 'rice', 'quantity_kg' => 1000, 'price_per_kg' => 30])->assertUnprocessable();
        $this->postJson('/api/listings', ['field_id' => $field->id, 'crop' => 'rice', 'quantity_kg' => 150, 'price_per_kg' => 30])->assertCreated();
    }

    public function test_offers_to_buy_posts_are_capped_too(): void
    {
        $farmer = $this->user('farmer');
        $field = $this->field($farmer);
        CropCycle::create(['field_id' => $field->id, 'crop' => 'rice', 'sown_on' => today()->subDays(130), 'expected_harvest_on' => today(), 'status' => 'harvested', 'actual_yield_kg' => 1000, 'harvested_on' => today()]);
        $buyer = $this->user('buyer', ['buyer_type' => 'broker']);
        $post = BuyPost::create(['buyer_id' => $buyer->id, 'crop' => 'rice', 'quantity_kg' => 50000, 'price_per_kg' => 30, 'district' => 'Mymensingh']);
        $other = BuyPost::create(['buyer_id' => $buyer->id, 'crop' => 'rice', 'quantity_kg' => 50000, 'price_per_kg' => 31, 'district' => 'Mymensingh']);

        Sanctum::actingAs($farmer);
        $this->postJson("/api/buy-posts/{$post->id}/offer", ['quantity_kg' => 5000, 'price_per_kg' => 30])->assertUnprocessable();
        $this->postJson("/api/buy-posts/{$post->id}/offer", ['quantity_kg' => 900, 'price_per_kg' => 30])->assertCreated();
        // The pending 900 kg already uses most of the 1200 kg cap.
        $this->postJson("/api/buy-posts/{$other->id}/offer", ['quantity_kg' => 900, 'price_per_kg' => 31])->assertUnprocessable();
    }

    public function test_nobody_can_sign_up_as_a_government_buyer(): void
    {
        $this->postJson('/api/auth/register', ['name' => 'Fake ministry', 'phone' => '01755555555', 'password' => 'secret123', 'role' => 'buyer', 'buyer_type' => 'government', 'district' => 'Dhaka'])
            ->assertUnprocessable()->assertJsonValidationErrors('buyer_type');
        $this->postJson('/api/auth/register', ['name' => 'Rice trader', 'phone' => '01755555556', 'password' => 'secret123', 'role' => 'buyer', 'buyer_type' => 'broker', 'district' => 'Dhaka'])
            ->assertCreated();
    }

    public function test_land_errors_are_in_bangla(): void
    {
        $farmer = $this->user('farmer');
        $field = $this->field($farmer);
        Sanctum::actingAs($farmer);
        $this->postJson("/api/fields/{$field->id}/plant", ['crop' => 'rice', 'sown_on' => today()->subDays(5)->toDateString()])->assertCreated();
        $this->postJson("/api/fields/{$field->id}/plant", ['crop' => 'rice', 'sown_on' => today()->subDays(5)->toDateString()])
            ->assertConflict()->assertJsonPath('message', 'এই জমিতে এখন ফসল আছে। আগে ফসল কাটুন।');
    }

    public function test_ai_labels_map_to_one_disease_id(): void
    {
        $this->assertSame('rice_blast', CropGuard::canonicalLabel('Leaf Blast'));
        $this->assertSame('rice_blast', CropGuard::canonicalLabel('rice-blast'));
        $this->assertSame('brown_spot', CropGuard::canonicalLabel('Brown Spot'));
        $this->assertSame('unknown', CropGuard::canonicalLabel('  '));
        $this->assertSame('some_new_pest', CropGuard::canonicalLabel('Some new pest'));
    }
}
