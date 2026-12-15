<?php

namespace Tests\Feature;

use App\Models\Field;
use App\Models\OfficerQuestion;
use App\Models\Scan;
use App\Models\User;
use App\Support\Area;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Officers work at district (DD), upazila (UAO) or union (SAAO) level and see only land,
 * scans, questions and reports in that area.
 */
class OfficerAreaTest extends TestCase
{
    use RefreshDatabase;

    private int $phone = 0;

    private function user(string $role, array $extra = []): User
    {
        $this->phone++;

        return User::create($extra + ['name' => "$role {$this->phone}", 'phone' => sprintf('0181%07d', $this->phone), 'password' => 'password', 'role' => $role, 'district' => 'Rangpur'])->fresh();
    }

    private function land(string $upazila, ?string $union, string $district = 'Rangpur'): Field
    {
        $farmer = $this->user('farmer', ['district' => $district, 'upazila' => $upazila, 'union_name' => $union]);

        return Field::create(['farmer_id' => $farmer->id, 'created_by' => $farmer->id, 'name' => "$upazila/$union", 'lat' => 25.7, 'lng' => 89.3, 'area_acres' => 1,
            'district' => $district, 'upazila' => $upazila, 'union_name' => $union,
            'boundary' => ['type' => 'Polygon', 'coordinates' => [[[89.3, 25.7], [89.301, 25.7], [89.301, 25.701], [89.3, 25.7]]]]]);
    }

    /** @return array<string, Field> */
    private function rangpur(): array
    {
        return [
            'mitha_a' => $this->land('Mithapukur', 'Balarhat'),
            'mitha_b' => $this->land('mithapukur upazila', 'Imadpur'),
            'pirganj' => $this->land('Pirganj', 'Chatra'),
            'unknown' => $this->land('', null),
            'dinajpur' => $this->land('Mithapukur', 'Balarhat', 'Dinajpur'),
        ];
    }

    private function fieldNames(): array
    {
        return collect($this->getJson('/api/dashboard/officer')->assertOk()->json('fields'))->pluck('name')->sort()->values()->all();
    }

    public function test_each_level_sees_only_its_own_area(): void
    {
        $this->rangpur();

        Sanctum::actingAs($this->user('officer', ['officer_level' => 'district']));
        $this->assertCount(4, $this->fieldNames());

        Sanctum::actingAs($this->user('officer', ['officer_level' => 'upazila', 'upazila' => 'Mithapukur']));
        $this->assertSame(['Mithapukur/Balarhat', 'mithapukur upazila/Imadpur'], $this->fieldNames());
        $this->getJson('/api/dashboard/officer')->assertJsonPath('area.level', 'upazila')->assertJsonPath('area.en', 'Mithapukur upazila, Rangpur');

        Sanctum::actingAs($this->user('officer', ['officer_level' => 'union', 'upazila' => 'Mithapukur', 'union_name' => 'balarhat union']));
        $this->assertSame(['Mithapukur/Balarhat'], $this->fieldNames());
    }

    public function test_officers_without_a_level_keep_district_access(): void
    {
        $this->rangpur();
        Sanctum::actingAs($this->user('officer'));
        $this->assertCount(4, $this->fieldNames());
        $this->getJson('/api/auth/me')->assertJsonPath('user.officer_level', 'district');
    }

    public function test_an_upazila_officer_with_no_upazila_on_record_sees_nothing(): void
    {
        $this->rangpur();
        Sanctum::actingAs($this->user('officer', ['officer_level' => 'upazila']));
        $this->assertSame([], $this->fieldNames());
    }

    public function test_review_queue_and_verdicts_stop_at_the_area_border(): void
    {
        $land = $this->rangpur();
        $inside = Scan::create(['field_id' => $land['mitha_a']->id, 'submitted_by' => $land['mitha_a']->farmer_id, 'ai' => ['severity' => 'high'], 'status' => 'pending']);
        $outside = Scan::create(['field_id' => $land['mitha_b']->id, 'submitted_by' => $land['mitha_b']->farmer_id, 'ai' => ['severity' => 'high'], 'status' => 'pending']);

        Sanctum::actingAs($this->user('officer', ['officer_level' => 'union', 'upazila' => 'Mithapukur', 'union_name' => 'Balarhat']));
        $this->getJson('/api/scans/queue')->assertOk()->assertJsonCount(1, 'scans')->assertJsonPath('scans.0.id', $inside->id);
        $this->getJson('/api/dashboard/officer')->assertJsonPath('stats.pending', 1);
        $this->postJson("/api/scans/{$outside->id}/review", ['verdict' => 'watch', 'title' => 'x', 'body' => 'y'])->assertForbidden();
        $this->postJson("/api/fields/{$land['mitha_b']->id}/guidance", ['title' => 'x', 'body' => 'y'])->assertForbidden();
        $this->getJson("/api/fields/{$land['mitha_b']->id}")->assertForbidden();
        $this->postJson("/api/scans/{$inside->id}/review", ['verdict' => 'watch', 'title' => 'Check', 'body' => 'Look'])->assertOk();

        // The upazila officer above them sees both.
        Sanctum::actingAs($this->user('officer', ['officer_level' => 'upazila', 'upazila' => 'Mithapukur']));
        $this->postJson("/api/scans/{$outside->id}/review", ['verdict' => 'watch', 'title' => 'Check', 'body' => 'Look'])->assertOk();
    }

    public function test_farmer_questions_go_to_the_officer_of_their_area(): void
    {
        $land = $this->rangpur();
        $ask = fn (Field $f, bool $withField) => OfficerQuestion::create(['farmer_id' => $f->farmer_id, 'asked_by' => $f->farmer_id, 'field_id' => $withField ? $f->id : null,
            'district' => 'Rangpur', 'question' => 'পাতা হলুদ কেন?', 'status' => 'open']);
        $mine = $ask($land['mitha_a'], true);
        $mineNoLand = $ask($land['mitha_a'], false);
        $other = $ask($land['pirganj'], true);

        Sanctum::actingAs($this->user('officer', ['officer_level' => 'union', 'upazila' => 'Mithapukur', 'union_name' => 'Balarhat']));
        $ids = collect($this->getJson('/api/officer/questions')->assertOk()->assertJsonPath('open', 2)->json('questions'))->pluck('id')->sort()->values()->all();
        $this->assertSame([$mine->id, $mineNoLand->id], $ids);
        $this->postJson("/api/officer/questions/{$other->id}/answer", ['answer' => 'দেখছি'])->assertForbidden();

        Sanctum::actingAs($this->user('officer', ['officer_level' => 'district']));
        $this->getJson('/api/officer/questions')->assertJsonPath('open', 3);
    }

    public function test_farmers_and_land_can_set_their_union(): void
    {
        $this->postJson('/api/auth/register', ['name' => 'Rahim', 'phone' => '01799999991', 'password' => 'secret123', 'role' => 'farmer', 'district' => 'Rangpur',
            'upazila' => ' mithapukur ', 'union_name' => 'Balarhat Union'])
            ->assertCreated()->assertJsonPath('user.upazila', 'Mithapukur')->assertJsonPath('user.union_name', 'Balarhat');

        $land = $this->land('Pirganj', null);
        Sanctum::actingAs($land->farmer);
        $this->patchJson("/api/fields/{$land->id}", ['upazila' => 'Mithapukur', 'union_name' => 'Imadpur'])
            ->assertOk()->assertJsonPath('field.union_name', 'Imadpur');

        Sanctum::actingAs($this->user('officer', ['officer_level' => 'union', 'upazila' => 'Mithapukur', 'union_name' => 'Imadpur']));
        $this->getJson("/api/fields/{$land->id}")->assertOk();
    }

    public function test_officers_are_provisioned_at_a_level(): void
    {
        $this->artisan('agrinest:provision', ['role' => 'officer', 'phone' => '01712345670', 'name' => 'SAAO', '--district' => 'Rangpur', '--level' => 'union', '--upazila' => 'Mithapukur'])
            ->expectsOutputToContain('Union officers need --union')->assertFailed();
        $this->artisan('agrinest:provision', ['role' => 'officer', 'phone' => '01712345670', 'name' => 'SAAO', '--district' => 'Rangpur', '--level' => 'union', '--upazila' => 'Mithapukur', '--union' => 'Balarhat'])
            ->expectsQuestion('Password (at least 8 characters)', 'secret1234')->assertSuccessful();

        $saao = User::where('phone', '01712345670')->first();
        $this->assertSame('union', $saao->officerLevel());
        $this->assertSame(['level' => 'union', 'district' => 'Rangpur', 'upazila' => 'Mithapukur', 'union_name' => 'Balarhat'], $saao->officerArea());
    }

    public function test_area_names_are_normalised(): void
    {
        $this->assertSame('Mithapukur', Area::upazila('  mithapukur   Upazila '));
        $this->assertSame("Cox's Bazar Sadar", Area::upazila("cox's bazar sadar"));
        $this->assertSame('মিঠাপুকুর', Area::upazila('মিঠাপুকুর উপজেলা'));
        $this->assertSame('Balarhat', Area::union('BALARHAT union'));
        $this->assertNull(Area::union('   '));
    }

    public function test_the_district_officer_is_told_about_land_lower_officers_cannot_see(): void
    {
        $this->rangpur();
        Sanctum::actingAs($this->user('officer', ['officer_level' => 'district']));
        // 'unknown' has neither upazila nor union; the Dinajpur land is outside the district.
        $this->getJson('/api/dashboard/officer')->assertOk()->assertJsonPath('stats.unplaced', 1);
    }

    public function test_missing_upazila_and_union_are_filled_from_the_profile_then_atlas(): void
    {
        config(['services.atlas.key' => 'test']);
        Http::fake(['*reverse-geocode*' => Http::response(['data' => [['addressComponents' => [
            ['longName' => 'Pirganj Upazila', 'types' => ['administrative_area_level_3']],
            ['longName' => 'Chatra Union', 'types' => ['administrative_area_level_4']],
        ]]]])]);
        $fromProfile = $this->land('Mithapukur', 'Balarhat');
        $fromProfile->forceFill(['upazila' => null, 'union_name' => null])->saveQuietly();
        $fromAtlas = $this->land('', null);
        $fromAtlas->farmer->forceFill(['upazila' => null])->saveQuietly();

        $this->artisan('agrinest:fields:locate')
            ->expectsOutputToContain("Filled from the farmer's profile: 1. From Atlas: 1. Still missing an upazila or union: 0.")
            ->assertSuccessful();

        $this->assertSame(['Mithapukur', 'Balarhat'], [$fromProfile->fresh()->upazila, $fromProfile->fresh()->union_name]);
        $this->assertSame(['Pirganj', 'Chatra'], [$fromAtlas->fresh()->upazila, $fromAtlas->fresh()->union_name]);
        $this->assertDatabaseHas('audit_logs', ['subject_type' => 'Field', 'subject_id' => $fromAtlas->id, 'action' => 'field.updated']);
    }
}
