<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class HealthTest extends TestCase
{
    use RefreshDatabase;

    public function test_live_probe_is_cheap_and_public(): void
    {
        $this->getJson('/api/health/live')->assertOk()->assertJsonPath('status', 'ok');
    }

    public function test_deep_health_reports_each_dependency_without_secrets(): void
    {
        config(['queue.default' => 'database']);
        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => now()->subMinutes(10)->getTimestamp(), 'created_at' => now()->getTimestamp()]);

        $res = $this->getJson('/api/health')->assertOk()
            ->assertJsonPath('checks.database.status', 'ok')
            ->assertJsonPath('checks.queue.pending', 1)
            ->assertJsonPath('checks.queue.failed', 0)
            ->assertJsonPath('checks.queue.status', 'degraded')
            ->assertJsonPath('status', 'degraded')
            ->assertJsonStructure(['checks' => ['disk' => ['free_mb', 'free_percent'], 'weather' => ['last_sync']]]);

        $body = $res->getContent();
        foreach (['password', (string) config('database.connections.'.config('database.default').'.host'), (string) config('app.key')] as $secret) {
            if ($secret !== '') {
                $this->assertStringNotContainsString($secret, $body);
            }
        }
    }

    public function test_every_response_carries_a_request_id(): void
    {
        $generated = $this->getJson('/api/health/live')->headers->get('X-Request-Id');
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', (string) $generated);

        $this->getJson('/api/health/live', ['X-Request-Id' => 'edge-abc12345'])->assertHeader('X-Request-Id', 'edge-abc12345');
        // A malformed upstream id is replaced, not echoed into logs.
        $this->assertNotSame("bad id\n", $this->getJson('/api/health/live', ['X-Request-Id' => "bad id\n"])->headers->get('X-Request-Id'));
    }
}
