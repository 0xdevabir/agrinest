<?php

namespace Tests\Feature;

use App\Models\OtpCode;
use App\Models\SmsLog;
use App\Models\User;
use App\Services\Sms\SmsSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** F4: sign in and reset a password with an SMS code (fixes farmers added by an agent never being able to sign in). */
class OtpLoginTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array{to: string, message: string}> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.sms.driver' => 'http']);
        $sent = &$this->sent;
        $this->app->instance(SmsSender::class, new class($sent) implements SmsSender
        {
            public function __construct(private array &$sent) {}

            public function send(string $to, string $message): array
            {
                $this->sent[] = ['to' => $to, 'message' => $message];

                return ['ok' => true, 'response' => 'ok', 'message_id' => 'm1'];
            }

            public function name(): string
            {
                return 'fake';
            }
        });
        User::create(['name' => 'Rahim', 'phone' => '01711000001', 'password' => 'not-known-to-anyone', 'role' => 'farmer', 'district' => 'Rangpur']);
    }

    private function code(): string
    {
        preg_match('/\d{6}/', end($this->sent)['message'], $m);

        return $m[0];
    }

    public function test_a_farmer_without_a_password_signs_in_with_an_sms_code(): void
    {
        $this->postJson('/api/auth/otp', ['phone' => '01711-000001', 'purpose' => 'login'])->assertOk()->assertJsonMissingPath('dev_code');
        $this->assertSame('8801711000001', $this->sent[0]['to']);
        $this->assertStringContainsString('কাউকে বলবেন না', $this->sent[0]['message']);

        // The code is never stored or logged in clear.
        $log = SmsLog::sole();
        $this->assertStringNotContainsString($this->code(), $log->body);
        $this->assertSame('sent', $log->status);
        $this->assertNotSame($this->code(), OtpCode::sole()->code_hash);

        $this->postJson('/api/auth/otp/verify', ['phone' => '01711000001', 'code' => $this->code()])
            ->assertOk()->assertJsonPath('user.name', 'Rahim')->assertJsonStructure(['token', 'expires_at']);
        // One use only.
        $this->postJson('/api/auth/otp/verify', ['phone' => '01711000001', 'code' => $this->code()])->assertUnprocessable();
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.login']);
    }

    public function test_unknown_numbers_get_the_same_answer_and_no_sms(): void
    {
        $known = $this->postJson('/api/auth/otp', ['phone' => '01711000001', 'purpose' => 'login'])->assertOk()->json('message');
        $unknown = $this->postJson('/api/auth/otp', ['phone' => '01799999999', 'purpose' => 'login'])->assertOk()->json('message');
        $this->assertSame($known, $unknown);
        $this->assertCount(1, $this->sent);
    }

    public function test_five_wrong_guesses_burn_the_code(): void
    {
        $this->postJson('/api/auth/otp', ['phone' => '01711000001', 'purpose' => 'login']);
        $right = $this->code();
        $wrong = $right === '111111' ? '222222' : '111111';
        foreach (range(1, 5) as $_) {
            $this->postJson('/api/auth/otp/verify', ['phone' => '01711000001', 'code' => $wrong])->assertUnprocessable();
        }
        $this->postJson('/api/auth/otp/verify', ['phone' => '01711000001', 'code' => $right])->assertUnprocessable();
    }

    public function test_codes_expire_and_a_new_request_replaces_the_old_code(): void
    {
        $this->postJson('/api/auth/otp', ['phone' => '01711000001', 'purpose' => 'login']);
        $first = $this->code();
        $this->postJson('/api/auth/otp', ['phone' => '01711000001', 'purpose' => 'login']);
        $this->postJson('/api/auth/otp/verify', ['phone' => '01711000001', 'code' => $first])->assertUnprocessable();

        $second = $this->code();
        $this->travel(6)->minutes();
        $this->postJson('/api/auth/otp/verify', ['phone' => '01711000001', 'code' => $second])->assertUnprocessable();
    }

    public function test_sms_flooding_is_limited_per_number(): void
    {
        foreach (range(1, 3) as $_) {
            $this->postJson('/api/auth/otp', ['phone' => '01711000001', 'purpose' => 'login'])->assertOk();
        }
        $this->postJson('/api/auth/otp', ['phone' => '01711000001', 'purpose' => 'login'])->assertStatus(429);
        $this->assertCount(3, $this->sent);
    }

    public function test_reset_sets_a_new_password_and_signs_out_other_devices(): void
    {
        $user = User::sole();
        $old = $user->createToken('old')->plainTextToken;
        $this->postJson('/api/auth/otp', ['phone' => '01711000001', 'purpose' => 'reset']);
        // A login code cannot reset a password.
        $this->postJson('/api/auth/password/reset', ['phone' => '01711000001', 'code' => '000000', 'password' => 'new-pass-123'])->assertUnprocessable();
        $this->postJson('/api/auth/password/reset', ['phone' => '01711000001', 'code' => $this->code(), 'password' => 'new-pass-123'])->assertOk()->assertJsonStructure(['token']);

        $this->assertSame(0, $user->tokens()->where('name', 'old')->count());
        $this->postJson('/api/auth/login', ['phone' => '01711000001', 'password' => 'new-pass-123'])->assertOk();
        $this->assertNotEmpty($old);
    }

    public function test_local_demos_with_the_log_driver_show_the_code(): void
    {
        config(['services.sms.driver' => 'log']);
        $code = $this->postJson('/api/auth/otp', ['phone' => '01711000001', 'purpose' => 'login'])->json('dev_code');
        $this->assertSame($this->code(), $code);
    }
}
