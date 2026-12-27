<?php

namespace Tests\Feature\Ci;

use Tests\TestCase;

class CommitPolicyTest extends TestCase
{
    public function test_ci_runs_lint_tests_build_secret_scan_and_audits_against_postgres(): void
    {
        $workflow = file_get_contents(base_path('.github/workflows/ci.yml'));

        $this->assertStringContainsString('pull_request:', $workflow);
        $this->assertStringContainsString('push:', $workflow);
        $this->assertStringContainsString('image: postgres:17', $workflow);
        $this->assertStringContainsString('postgresql-client-17', $workflow);
        $this->assertStringContainsString(' age ', $workflow);
        $this->assertStringContainsString('php-version: "8.5"', $workflow);
        $this->assertStringContainsString('node-version: "24"', $workflow);
        $this->assertStringContainsString('composer install --no-interaction', $workflow);
        $this->assertStringContainsString('composer lint', $workflow);
        $this->assertStringContainsString('php artisan test', $workflow);
        $this->assertStringContainsString('npm ci', $workflow);
        $this->assertStringContainsString('npm test', $workflow);
        $this->assertStringContainsString('npm run build', $workflow);
        $this->assertStringContainsString('npm audit --audit-level=high', $workflow);
        $this->assertStringContainsString('composer audit --locked', $workflow);
        $this->assertStringContainsString('gitleaks/gitleaks-action@v2', $workflow);
        $this->assertStringContainsString('scripts/ci/check-commit-message.sh', $workflow);
        $this->assertStringContainsString('--identity', $workflow);
        $this->assertStringContainsString('git show -s --format=%B', $workflow);
        $this->assertStringNotContainsString('sqlite', strtolower($workflow));
    }

    public function test_composer_install_hook_sets_core_hooks_path_and_hook_delegates_to_checker(): void
    {
        $composer = json_decode(file_get_contents(base_path('composer.json')), true, 512, JSON_THROW_ON_ERROR);

        $this->assertArrayHasKey('hooks:install', $composer['scripts']);
        $this->assertContains('git config core.hooksPath scripts/hooks', $composer['scripts']['hooks:install']);

        $hook = file_get_contents(base_path('scripts/hooks/commit-msg'));
        $this->assertStringContainsString('#!/usr/bin/env bash', $hook);
        $this->assertStringContainsString('../ci/check-commit-message.sh', $hook);

        $checker = file_get_contents(base_path('scripts/ci/check-commit-message.sh'));
        $this->assertStringContainsString('set -euo pipefail', $checker);
        $this->assertStringContainsString('Co-Authored-By', $checker);
        $this->assertStringContainsString('Signed-off-by', $checker);
        $this->assertStringContainsString('generated-by|ai-assisted|claude|codex|copilot|gemini|chatgpt|openai|anthropic', $checker);

        $agents = file_get_contents(base_path('AGENTS.md'));
        $this->assertStringContainsString('composer hooks:install', $agents);
        $this->assertStringContainsString('scripts/ci/check-commit-message.sh', $agents);
    }

    public function test_checker_rejects_ai_attribution_and_accepts_human_sign_off(): void
    {
        $script = base_path('scripts/ci/check-commit-message.sh');
        $bash = $this->bashBinary();

        $cases = [
            ["T-002: contoh\n\nCo-Authored-By: Orang <orang@example.test>\n", false],
            ["T-002: contoh\n\nco-authored-by: Orang <orang@example.test>\n", false],
            ["T-002: contoh\n\nGenerated-by: Alat <alat@example.test>\n", false],
            ["T-002: contoh\n\nClaude\n", false],
            ["T-002: contoh\n\nDibantu Codex untuk tes ini.\n", false],
            ["T-002: contoh\n\nSigned-off-by: Budi Santoso <budi@example.test>\n", true],
            ["T-002: contoh\n\nSigned-off-by: Claude Manusia <claude.manusia@example.test>\n", true],
            ["T-002: contoh pesan biasa\n\nPenjelasan tanpa atribusi.\n", true],
            ["# Co-Authored-By: komentar template\nT-002: contoh\n", true],
        ];

        foreach ($cases as $index => [$message, $shouldPass]) {
            $file = tempnam(sys_get_temp_dir(), 'vesa-commit-msg-');
            $this->assertIsString($file);
            file_put_contents($file, $message);

            try {
                [$exitCode, $output] = $this->runBash($bash, $script, [$file]);

                if ($shouldPass) {
                    $this->assertSame(0, $exitCode, "Kasus {$index} seharusnya diterima: {$output}");
                } else {
                    $this->assertNotSame(0, $exitCode, "Kasus {$index} seharusnya ditolak: {$message}");
                    $this->assertStringContainsString('Commit ditolak', $output);
                }
            } finally {
                @unlink($file);
            }
        }
    }

    public function test_checker_rejects_ai_author_or_committer_identity(): void
    {
        $script = base_path('scripts/ci/check-commit-message.sh');
        $bash = $this->bashBinary();

        [$rejectedCode, $rejectedOutput] = $this->runBash($bash, $script, [
            '--identity',
            'Claude',
            'noreply@anthropic.com',
            'Budi Santoso',
            'budi@example.test',
        ]);

        $this->assertNotSame(0, $rejectedCode);
        $this->assertStringContainsString('Commit ditolak', $rejectedOutput);

        [$acceptedCode, $acceptedOutput] = $this->runBash($bash, $script, [
            '--identity',
            'Budi Santoso',
            'budi@example.test',
            'Siti Aminah',
            'siti@example.test',
        ]);

        $this->assertSame(0, $acceptedCode, $acceptedOutput);
    }

    private function bashBinary(): string
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $gitBash = 'C:/Program Files/Git/bin/bash.exe';

            if (is_file($gitBash)) {
                return $gitBash;
            }
        }

        return 'bash';
    }

    /**
     * @param  list<string>  $arguments
     * @return array{0: int, 1: string}
     */
    private function runBash(string $bash, string $script, array $arguments): array
    {
        $command = array_merge([$bash, $script], $arguments);
        $pipes = [];
        $process = proc_open(
            $command,
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            base_path(),
            null,
            ['bypass_shell' => true],
        );

        $this->assertIsResource($process);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        return [$exitCode, trim((string) $stdout."\n".(string) $stderr)];
    }
}
