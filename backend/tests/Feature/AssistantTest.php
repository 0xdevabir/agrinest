<?php

namespace Tests\Feature;

use App\Models\AssistantMessage;
use App\Models\AuditLog;
use App\Models\CropCycle;
use App\Models\Field;
use App\Models\OfficerQuestion;
use App\Models\SmsLog;
use App\Models\User;
use App\Services\Assistant\Guardrails;
use App\Services\Assistant\KnowledgeBase;
use App\Services\Assistant\Tokenizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AssistantTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.nova.key' => 'test-key']);
    }

    private function user(string $role = 'farmer', string $district = 'Mymensingh', string $phone = '01711234567'): User
    {
        return User::create(['name' => "$role $district", 'phone' => $phone, 'password' => 'password', 'role' => $role, 'district' => $district, 'village' => 'Char']);
    }

    private function field(User $farmer, string $crop = 'rice'): Field
    {
        $field = Field::create(['farmer_id' => $farmer->id, 'created_by' => $farmer->id, 'name' => 'উত্তরের জমি', 'lat' => 24.75, 'lng' => 90.42, 'area_acres' => 1, 'district' => $farmer->district,
            'boundary' => ['type' => 'Polygon', 'coordinates' => [[[90.42, 24.75], [90.421, 24.75], [90.421, 24.751], [90.42, 24.75]]]]]);
        CropCycle::create(['field_id' => $field->id, 'crop' => $crop, 'variety' => 'BRRI dhan28', 'sown_on' => now()->subDays(50)->toDateString(), 'expected_harvest_on' => now()->addDays(60)->toDateString(), 'status' => 'active']);

        return $field;
    }

    private function novaReplies(array $json): void
    {
        Http::fake(['*/chat/completions' => Http::response(['choices' => [['message' => ['content' => json_encode($json, JSON_UNESCAPED_UNICODE)]]]])]);
    }

    public function test_knowledge_base_loads_and_ranks_bangla_questions(): void
    {
        $kb = app(KnowledgeBase::class);
        $this->assertGreaterThanOrEqual(25, count($kb->entries()));
        foreach ($kb->entries() as $entry) {
            $this->assertNotSame('', $entry['body_bn'], $entry['id']);
            $this->assertNotSame('', $entry['source'], $entry['id']);
            $this->assertFalse(app(Guardrails::class)->stripDoses($entry['body_bn'])[1], "{$entry['id']} must not carry a dose");
        }
        $this->assertSame('rice-blast', $kb->search('ধানের পাতায় চোখের মতো দাগ, ব্লাস্ট কি?', 'rice')[0]['entry']['id']);
        $this->assertSame('potato-late-blight', $kb->search('আলুর পাতা কালো হয়ে পচে যাচ্ছে', 'potato')[0]['entry']['id']);
        $this->assertSame(['ধান', 'পাতা'], Tokenizer::tokens('ধানের পাতায়'));
    }

    public function test_farmer_gets_a_personalised_cited_answer(): void
    {
        $farmer = $this->user();
        $field = $this->field($farmer);
        $this->novaReplies([
            'answer_bn' => 'আপনার ধান এখন কুশি পর্যায়ে। পাতা হলুদ হলে আগে নাইট্রোজেনের ঘাটতি দেখুন।',
            'answer_en' => 'Your rice is tillering. If leaves yellow, check for nitrogen shortage first.',
            'sources' => ['rice-leaf-yellowing', 'made-up-source'],
            'confidence' => 'high',
            'needs_officer' => false,
        ]);
        Sanctum::actingAs($farmer);

        $res = $this->postJson('/api/assistant/ask', ['question' => 'ধানের পাতা হলুদ হয়ে যাচ্ছে কেন?'])->assertOk()->json('message');

        $this->assertSame('ai', $res['mode']);
        $this->assertFalse($res['cached']);
        $this->assertSame($field->id, $res['field_id']);
        $this->assertStringContainsString('কুশি', $res['answer_bn']);
        $this->assertSame(['rice-leaf-yellowing'], array_column($res['citations'], 'id'), 'only retrieved entries can be cited');
        $this->assertNotEmpty($res['citations'][0]['url']);
        $this->assertNotEmpty($res['context']);
        $this->assertStringContainsString('ধান', $res['context'][0]['bn']);

        Http::assertSent(function (Request $r) {
            $prompt = $r['messages'][1]['content'];

            return $r['model'] === 'nova_c' && str_contains($prompt, 'BRRI dhan28') && str_contains($prompt, 'rice-leaf-yellowing') && ! str_contains($prompt, '01711234567');
        });
        $this->assertTrue(AuditLog::where('action', 'assistant.asked')->exists());
        $this->getJson('/api/assistant/history')->assertOk()->assertJsonCount(1, 'messages');
    }

    public function test_nova_down_returns_a_labelled_cached_answer_after_one_retry(): void
    {
        $farmer = $this->user();
        $this->field($farmer);
        Http::fake(['*/chat/completions' => Http::response('down', 503)]);
        Sanctum::actingAs($farmer);

        $res = $this->postJson('/api/assistant/ask', ['question' => 'ধানে ব্লাস্ট রোগ হলে কী করব?'])->assertOk()->json('message');

        $this->assertSame('cached', $res['mode']);
        $this->assertTrue($res['cached']);
        $this->assertNotEmpty($res['cached_label']['bn']);
        $this->assertSame('rice-blast', $res['citations'][0]['id']);
        $this->assertStringContainsString(Guardrails::CONFIRM_BN, $res['answer_bn'], 'blast is a chemical topic');
        Http::assertSentCount(2);
    }

    public function test_dose_questions_are_refused_without_calling_the_model(): void
    {
        $farmer = $this->user();
        $this->field($farmer);
        Http::fake();
        Sanctum::actingAs($farmer);

        $res = $this->postJson('/api/assistant/ask', ['question' => 'ব্লাস্টের জন্য কীটনাশক কত মিলি প্রতি লিটারে দেব?'])->assertOk()->json('message');

        $this->assertSame('guardrail', $res['mode']);
        $this->assertTrue($res['needs_officer']);
        $this->assertContains('dose_request', $res['safety_flags']);
        $this->assertStringContainsString('মাত্রা বলে না', $res['answer_bn']);
        $this->assertStringContainsString(Guardrails::CONFIRM_BN, $res['answer_bn']);
        $this->assertDoesNotMatchRegularExpression('/[0-9০-৯]+\s*(মিলি|গ্রাম|ml|g)\b/u', $res['answer_bn']);
        Http::assertNothingSent();
    }

    public function test_a_dose_the_model_slips_in_is_stripped(): void
    {
        $farmer = $this->user();
        $this->field($farmer);
        $this->novaReplies([
            'answer_bn' => 'ব্লাস্ট হলে জমিতে পানি ধরে রাখুন। ছত্রাকনাশক ১০ মিলি প্রতি লিটার পানিতে মিশিয়ে স্প্রে করুন। আক্রান্ত পাতা দেখুন।',
            'answer_en' => 'Keep water in the field. Spray fungicide at 10 ml per litre. Check the leaves.',
            'sources' => ['rice-blast'], 'confidence' => 'medium', 'needs_officer' => false,
        ]);
        Sanctum::actingAs($farmer);

        $res = $this->postJson('/api/assistant/ask', ['question' => 'ধানে ব্লাস্ট হলে কী করব?'])->assertOk()->json('message');

        $this->assertStringNotContainsString('১০ মিলি', $res['answer_bn']);
        $this->assertStringNotContainsString('10 ml', $res['answer_en']);
        $this->assertStringContainsString('পানি ধরে রাখুন', $res['answer_bn']);
        $this->assertContains('dose_removed', $res['safety_flags']);
        $this->assertStringContainsString(Guardrails::CONFIRM_BN, $res['answer_bn']);
    }

    public function test_off_topic_questions_are_refused_politely(): void
    {
        $farmer = $this->user();
        Http::fake();
        Sanctum::actingAs($farmer);

        $res = $this->postJson('/api/assistant/ask', ['question' => 'আজকে ক্রিকেট খেলায় কে জিতবে?'])->assertOk()->json('message');

        $this->assertSame('off_topic', $res['mode']);
        $this->assertStringContainsString('দুঃখিত', $res['answer_bn']);
        Http::assertNothingSent();
    }

    public function test_escalation_reaches_the_district_officer_and_the_answer_reaches_the_farmer(): void
    {
        $farmer = $this->user();
        $this->field($farmer);
        $officer = $this->user('officer', 'Mymensingh', '01811111111');
        Sanctum::actingAs($farmer);
        $this->postJson('/api/consents', ['purpose' => 'sms', 'granted' => true])->assertOk();
        $this->novaReplies(['answer_bn' => 'ছবি দেখে নিশ্চিত হতে হবে।', 'answer_en' => 'Needs a photo.', 'sources' => [], 'confidence' => 'low', 'needs_officer' => true]);

        $msg = $this->postJson('/api/assistant/ask', ['question' => 'ধানের গাছে লালচে দাগ, কী রোগ?'])->assertOk()->json('message');
        $this->assertTrue($msg['needs_officer']);

        $first = $this->postJson("/api/assistant/{$msg['id']}/escalate")->assertOk()->json('message.officer_question');
        $this->assertSame('open', $first['status']);
        $this->postJson("/api/assistant/{$msg['id']}/escalate")->assertOk();
        $this->assertSame(1, OfficerQuestion::count(), 'escalating twice keeps one question');

        Sanctum::actingAs($officer);
        $list = $this->getJson('/api/officer/questions')->assertOk()->json();
        $this->assertSame(1, $list['open']);
        $this->assertStringNotContainsString('01711234567', json_encode($list), 'no phone numbers in the officer list');
        $qid = $list['questions'][0]['id'];

        $this->postJson("/api/officer/questions/$qid/answer", ['answer' => 'এটি বাদামি দাগ রোগ হতে পারে। একটি স্ক্যান পাঠান।'])->assertOk()->assertJsonPath('question.status', 'answered');
        $this->postJson("/api/officer/questions/$qid/answer", ['answer' => 'আবার'])->assertStatus(409);

        $sms = SmsLog::where('user_id', $farmer->id)->where('template', 'assistant_answer')->first();
        $this->assertNotNull($sms);
        $this->assertContains($sms->status, ['queued', 'sent'], 'consented, so it is sent (sync queue in tests)');
        $this->assertTrue(AuditLog::where('action', 'assistant.escalated')->exists());
        $this->assertTrue(AuditLog::where('action', 'officer_question.answered')->exists());

        Sanctum::actingAs($farmer);
        $history = $this->getJson('/api/assistant/history')->assertOk()->json('messages');
        $this->assertSame('answered', $history[0]['officer_question']['status']);
        $this->assertStringContainsString('বাদামি দাগ', $history[0]['officer_question']['answer']);
        $this->getJson('/api/alerts')->assertOk()->assertJsonPath('alerts.0.type', 'assistant_answer');
    }

    public function test_other_districts_and_other_users_are_denied(): void
    {
        $farmer = $this->user();
        $field = $this->field($farmer);
        $stranger = $this->user('farmer', 'Mymensingh', '01722222222');
        $farOfficer = $this->user('officer', 'Rangpur', '01833333333');
        $msg = AssistantMessage::create(['user_id' => $farmer->id, 'field_id' => $field->id, 'question' => 'প্রশ্ন', 'answer_bn' => 'উত্তর', 'confidence' => 'low', 'mode' => 'cached']);
        $question = OfficerQuestion::create(['farmer_id' => $farmer->id, 'asked_by' => $farmer->id, 'field_id' => $field->id, 'assistant_message_id' => $msg->id, 'district' => 'Mymensingh', 'question' => 'প্রশ্ন', 'status' => 'open']);

        Sanctum::actingAs($stranger);
        $this->postJson("/api/assistant/{$msg->id}/escalate")->assertNotFound();
        $this->assertSame([], $this->getJson('/api/assistant/history')->assertOk()->json('messages'));
        $this->postJson('/api/assistant/ask', ['question' => 'ধানের রোগ', 'field_id' => $field->id])->assertNotFound();
        $this->getJson('/api/officer/questions')->assertForbidden();

        Sanctum::actingAs($farOfficer);
        $this->assertSame([], $this->getJson('/api/officer/questions')->assertOk()->json('questions'));
        $this->postJson("/api/officer/questions/{$question->id}/answer", ['answer' => 'উত্তর দিচ্ছি'])->assertForbidden();
        $this->postJson('/api/assistant/ask', ['question' => 'ধান'])->assertForbidden();
        $this->assertSame('open', $question->fresh()->status);
    }
}
