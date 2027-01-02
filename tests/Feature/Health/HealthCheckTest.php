<?php

namespace Tests\Feature\Health;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class HealthCheckTest extends TestCase
{
    public function test_health_returns_200_with_minimal_body_when_healthy(): void
    {
        $response = $this->get('/up');

        $response->assertOk();
        $response->assertExactJson(['status' => 'ok']);
        $response->assertHeader('Cache-Control', 'no-store, private');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeaderMissing('X-Powered-By');

        $body = (string) $response->getContent();
        $this->assertStringNotContainsString('Laravel', $body);
        $this->assertStringNotContainsString('PHP', $body);
        $this->assertStringNotContainsString((string) config('app.key'), $body);
    }

    public function test_health_returns_503_when_database_is_unreachable(): void
    {
        $connection = config('database.connections.pgsql');
        $originalHost = $connection['host'];
        $originalPort = $connection['port'];

        try {
            config()->set('database.connections.pgsql.host', '127.0.0.1');
            config()->set('database.connections.pgsql.port', 1);
            DB::purge('pgsql');

            $response = $this->get('/up');

            $response->assertStatus(503);
            $response->assertExactJson(['status' => 'unavailable']);
            $this->assertStringNotContainsString('SQLSTATE', (string) $response->getContent());
        } finally {
            config()->set('database.connections.pgsql.host', $originalHost);
            config()->set('database.connections.pgsql.port', $originalPort);
            DB::purge('pgsql');
        }
    }

    public function test_health_returns_503_when_disk_is_missing_or_below_threshold(): void
    {
        $originalPath = config('vesa.health.disk_path');
        $originalMinFree = config('vesa.health.min_free_bytes');

        try {
            config()->set('vesa.health.disk_path', storage_path('tidak-ada-direktori-ini'));
            $this->get('/up')->assertStatus(503)->assertExactJson(['status' => 'unavailable']);

            config()->set('vesa.health.disk_path', storage_path());
            config()->set('vesa.health.min_free_bytes', PHP_INT_MAX);
            $this->get('/up')->assertStatus(503)->assertExactJson(['status' => 'unavailable']);
        } finally {
            config()->set('vesa.health.disk_path', $originalPath);
            config()->set('vesa.health.min_free_bytes', $originalMinFree);
        }
    }

    public function test_health_melaporkan_peringatan_disk_saat_pemakaian_di_atas_ambang(): void
    {
        $originalThreshold = config('vesa.health.disk_warn_percent');
        Log::spy();

        try {
            config()->set('vesa.health.disk_warn_percent', -1);

            $this->get('/up')->assertOk()->assertExactJson(['status' => 'ok']);

            Log::shouldHaveReceived('warning')
                ->atLeast()
                ->once()
                ->withArgs(fn (string $message, array $context = []): bool => str_contains($message, 'disk')
                    && array_key_exists('usage_percent', $context)
                    && array_key_exists('threshold_percent', $context));
        } finally {
            config()->set('vesa.health.disk_warn_percent', $originalThreshold);
        }
    }

    public function test_health_returns_503_when_queue_connection_is_invalid(): void
    {
        $original = config('queue.default');

        try {
            config()->set('queue.default', 'koneksi-tidak-ada');
            $this->get('/up')->assertStatus(503)->assertExactJson(['status' => 'unavailable']);
        } finally {
            config()->set('queue.default', $original);
        }
    }

    public function test_health_is_rate_limited(): void
    {
        $original = config('vesa.health.rate_limit_per_minute');

        try {
            config()->set('vesa.health.rate_limit_per_minute', 2);

            $this->get('/up')->assertOk();
            $this->get('/up')->assertOk();
            $this->get('/up')->assertStatus(429);
        } finally {
            config()->set('vesa.health.rate_limit_per_minute', $original);
        }
    }

    public function test_health_remains_reachable_during_maintenance_mode(): void
    {
        $this->artisan('down')->assertSuccessful();

        try {
            $this->get('/up')->assertOk()->assertExactJson(['status' => 'ok']);
        } finally {
            $this->artisan('up')->assertSuccessful();
        }
    }
}
