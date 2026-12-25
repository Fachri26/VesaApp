<?php

namespace Tests\Feature\Foundation;

use App\Support\Wib;
use Tests\TestCase;

class ProjectSetupTest extends TestCase
{
    public function test_application_timezone_is_utc(): void
    {
        $this->assertSame('UTC', config('app.timezone'));
    }

    public function test_wib_helper_returns_plus_seven_offset_for_24_december_2026(): void
    {
        $wib = Wib::parse('2026-12-24 07:00:00');

        $this->assertSame('Asia/Jakarta', $wib->timezoneName);
        $this->assertSame('+07:00', $wib->format('P'));
        $this->assertSame('2026-12-24 07:00:00', $wib->format('Y-m-d H:i:s'));

        $utc = Wib::toUtc($wib);

        $this->assertSame('UTC', $utc->timezoneName);
        $this->assertSame('2026-12-24 00:00:00', $utc->format('Y-m-d H:i:s'));
    }

    public function test_env_example_contains_blank_keys_only(): void
    {
        $lines = file(base_path('.env.example'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        $this->assertNotEmpty($lines);

        foreach ($lines as $line) {
            if (str_starts_with(trim($line), '#')) {
                continue;
            }

            $this->assertMatchesRegularExpression('/^[A-Z0-9_]+=$/', $line);
        }
    }

    public function test_gitignore_protects_secrets_and_business_assets(): void
    {
        $gitignore = file_get_contents(base_path('.gitignore'));

        $required = [
            '.env',
            '/storage/app/private',
            '/storage/app/business-assets',
            '/asset',
            '*.dump',
            '*.sql.gz',
            '/storage/app/exports',
        ];

        foreach ($required as $pattern) {
            $this->assertStringContainsString($pattern, $gitignore);
        }
    }

    public function test_composer_locks_php_version_and_required_extensions(): void
    {
        $composer = json_decode(file_get_contents(base_path('composer.json')), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('8.5.*', $composer['require']['php']);
        $this->assertArrayHasKey('ext-pdo_pgsql', $composer['require']);
        $this->assertArrayHasKey('ext-intl', $composer['require']);
        $this->assertArrayHasKey('ext-mbstring', $composer['require']);
    }

    public function test_vesa_config_holds_thresholds_retention_and_timeouts(): void
    {
        $this->assertSame(7, config('vesa.retention.raw_message_days'));
        $this->assertSame(14, config('vesa.retention.masked_text_days'));
        $this->assertSame(30, config('vesa.retention.failed_message_max_days'));
        $this->assertSame(12, config('vesa.retention.parse_results_months'));
        $this->assertSame(30, config('vesa.retention.unregistered_sender_days'));

        $this->assertSame(3900, config('vesa.thresholds.message_long'));
        $this->assertSame(3, config('vesa.thresholds.max_questions'));
        $this->assertSame(100_000, config('vesa.thresholds.nominal_confirm_below'));
        $this->assertSame(1_000_000, config('vesa.thresholds.nominal_confirm_above'));

        $this->assertSame(2, config('vesa.timeouts.message_lease_minutes'));
        $this->assertSame(12, config('vesa.timeouts.confirmation_hours'));
        $this->assertSame(1_048_576, config('vesa.timeouts.webhook_max_body_bytes'));
    }
}
