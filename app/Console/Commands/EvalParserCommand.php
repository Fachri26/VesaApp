<?php

namespace App\Console\Commands;

use App\Services\Parser\Ai\AiParseRequest;
use App\Services\Parser\Ai\FakeAiParser;
use App\Services\Parser\Ai\ParseResultSchema;
use App\Services\Parser\Decision\DecisionEngine;
use App\Services\Parser\Decision\ParsedEntry;
use App\Services\Parser\Header\ConversationHeaderParser;
use App\Services\Parser\Header\HeaderContext;
use App\Services\Parser\Header\HeaderParseException;
use App\Services\Parser\Text\MaskContext;
use App\Services\Parser\Text\Masker;
use App\Services\Parser\Time\ConversationContext;
use App\Support\Wib;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use JsonException;
use Throwable;

class EvalParserCommand extends Command
{
    private const FIELDS = ['tanggal', 'jam', 'nominal', 'klien', 'masalah', 'kategori'];

    /**
     * Setiap cabang IMG-2 wajib punya minimal satu tes yang menyebut ID tesnya.
     *
     * @var array<string, string>
     */
    public const BRANCH_COVERAGE = [
        'ID tidak terdaftar -> catat ringkas' => 'FailSafeAcceptanceTest::test_unregistered_sender_is_ignored_and_logged_without_text',
        'Jelas -> simpan' => 'ParserAcceptanceTest::test_clear_schedule_with_header_is_direct_save',
        'Ragu -> tanya lewat tombol' => 'ParserAcceptanceTest::test_ambiguous_time_asks_question',
        'Dijawab -> simpan' => 'ConfirmationAcceptanceTest::test_approved_callback_saves_single_schedule',
        'Diam 12 jam -> Perlu ditinjau' => 'ConfirmationAcceptanceTest::test_unanswered_confirmation_expires_to_waiting_review',
        'Mirip atau bentrok (titik sambung)' => 'ParserAcceptanceTest::test_similarity_hook_is_noop_without_blocking_clear_flow',
    ];

    protected $signature = 'parser:eval
        {--cases= : Berkas set uji JSON}
        {--responses= : Berkas respons AI palsu JSON}
        {--report=docs/gates/F1-REPORT.md : Lokasi laporan Markdown}';

    protected $description = 'Menjalankan set uji parser secara offline dan menulis laporan akurasi per field.';

    public function handle(
        ConversationHeaderParser $headers,
        Masker $masker,
        ParseResultSchema $schema,
        DecisionEngine $engine,
    ): int {
        $casesPath = $this->resolvePath((string) ($this->option('cases') ?: 'tests/Fixtures/parser/eval/cases.json'));
        $responsesPath = $this->resolvePath((string) ($this->option('responses') ?: 'tests/Fixtures/parser/ai_responses/eval.json'));

        $cases = $this->readJson($casesPath);

        if (! is_array($cases) || ! array_is_list($cases)) {
            $this->error('Set uji harus berupa daftar kasus.');

            return self::FAILURE;
        }

        $fake = FakeAiParser::fromFile($responsesPath, $schema);
        $fieldMatches = array_fill_keys(self::FIELDS, 0);
        $fieldTotals = array_fill_keys(self::FIELDS, 0);
        $failures = [];

        foreach ($cases as $case) {
            if (! is_array($case)) {
                continue;
            }

            $id = (string) ($case['id'] ?? 'tanpa-id');
            $expected = is_array($case['expected'] ?? null) ? $case['expected'] : [];

            foreach (self::FIELDS as $field) {
                $fieldTotals[$field]++;
            }

            try {
                $actual = $this->evaluateCase($case, $headers, $masker, $fake, $engine);
            } catch (HeaderParseException $exception) {
                $actual = array_fill_keys(self::FIELDS, null);
                $failures[] = ['id' => $id, 'field' => 'header', 'expected' => 'valid', 'actual' => $exception->getMessage()];
            } catch (Throwable $exception) {
                $actual = array_fill_keys(self::FIELDS, null);
                $failures[] = ['id' => $id, 'field' => 'galat', 'expected' => 'selesai', 'actual' => class_basename($exception)];
            }

            foreach (self::FIELDS as $field) {
                $want = $expected[$field] ?? null;
                $got = $actual[$field] ?? null;

                if ($this->sameValue($want, $got)) {
                    $fieldMatches[$field]++;
                } else {
                    $failures[] = [
                        'id' => $id,
                        'field' => $field,
                        'expected' => $want,
                        'actual' => $got,
                    ];
                }
            }
        }

        $n = count($cases);
        $reportPath = $this->resolvePath((string) ($this->option('report') ?: 'docs/gates/F1-REPORT.md'));
        $this->writeReport($reportPath, $n, $fieldMatches, $fieldTotals, $failures);

        $this->info("parser:eval selesai: {$n} kasus, laporan ditulis ke {$reportPath}.");

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $case
     * @return array<string, mixed>
     */
    private function evaluateCase(
        array $case,
        ConversationHeaderParser $headers,
        Masker $masker,
        FakeAiParser $fake,
        DecisionEngine $engine,
    ): array {
        $receivedAt = CarbonImmutable::parse((string) ($case['received_at'] ?? '2026-12-23T10:00:00+07:00'))
            ->setTimezone('UTC');
        $technicians = array_values(array_filter(
            array_map('strval', (array) ($case['technician_names'] ?? [])),
            static fn (string $name): bool => trim($name) !== '',
        ));
        $conversation = $headers->parse((string) $case['input'], new HeaderContext($receivedAt, $technicians));
        $masked = $masker->maskForAi($conversation, new MaskContext);
        $result = $fake->parse(new AiParseRequest(
            $masked,
            Wib::fromUtc($receivedAt)->startOfDay(),
        ));
        $parsed = ParsedEntry::fromAiParseResult($result, $masked->placeholders);
        $context = ConversationContext::fromConversation($conversation, $receivedAt);
        $decision = $engine->decide($parsed, $context);
        $draft = is_array($decision->entryDraft) ? $decision->entryDraft : [];

        $clientName = null;

        if (isset($draft['client_id'])) {
            $clientName = DB::table('clients')->where('id', $draft['client_id'])->value('name');
        }

        $jam = null;

        if (isset($draft['starts_at']) && is_string($draft['starts_at'])) {
            $jam = CarbonImmutable::parse($draft['starts_at'], 'UTC')
                ->setTimezone(Wib::TIMEZONE)
                ->format('H:i');
        }

        return [
            'tanggal' => $draft['tanggal_wib'] ?? null,
            'jam' => $jam,
            'nominal' => $draft['amount'] ?? null,
            'klien' => $clientName,
            'masalah' => $draft['problem'] ?? $draft['item_name'] ?? null,
            'kategori' => $draft['category'] ?? null,
        ];
    }

    private function sameValue(mixed $expected, mixed $actual): bool
    {
        if ($expected === null || $actual === null) {
            return $expected === $actual;
        }

        if (is_numeric($expected) && is_numeric($actual)) {
            return (int) $expected === (int) $actual;
        }

        return mb_strtolower(trim((string) $expected)) === mb_strtolower(trim((string) $actual));
    }

    /**
     * @param  array<string, int>  $matches
     * @param  array<string, int>  $totals
     * @param  list<array<string, mixed>>  $failures
     */
    private function writeReport(string $path, int $n, array $matches, array $totals, array $failures): void
    {
        $lines = [
            '# Laporan Evaluasi Parser Fase 1',
            '',
            'Dihasilkan oleh `php artisan parser:eval` dari set uji sintetis di `tests/Fixtures/parser/eval/cases.json`.',
            'Set uji ini terpisah dari `resources/prompts/parser/few_shot.json` dan tidak memanggil Telegram, Gemini, atau jaringan.',
            '',
            '## Akurasi per field',
            '',
            '| Field | Cocok | n | Akurasi |',
            '|---|---:|---:|---:|',
        ];

        foreach (self::FIELDS as $field) {
            $total = $totals[$field] ?? 0;
            $accuracy = $total > 0 ? round(($matches[$field] / $total) * 100, 1) : 0.0;
            $lines[] = sprintf('| %s | %d | %d | %.1f%% |', $field, $matches[$field], $total, $accuracy);
        }

        $lines[] = '';
        $lines[] = "Jumlah kasus: n = {$n}.";
        $lines[] = '';
        $lines[] = '## Cakupan cabang IMG-2';
        $lines[] = '';
        $lines[] = '| Cabang | ID tes |';
        $lines[] = '|---|---|';

        foreach (self::BRANCH_COVERAGE as $branch => $testId) {
            $lines[] = sprintf('| %s | `%s` |', $this->cell($branch), $testId);
        }

        $lines[] = '';
        $lines[] = 'Keterpisahan set uji dari few-shot dikunci oleh `ParserAcceptanceTest::test_eval_fixtures_are_disjoint_from_few_shot_and_locked`.';
        $lines[] = '';
        $lines[] = '## Daftar kegagalan';
        $lines[] = '';

        if ($failures === []) {
            $lines[] = 'Tidak ada kegagalan pada set uji ini.';
        } else {
            $lines[] = '| ID | Field | Harapan | Hasil |';
            $lines[] = '|---|---|---|---|';

            foreach ($failures as $failure) {
                $lines[] = sprintf(
                    '| %s | %s | %s | %s |',
                    $this->cell($failure['id'] ?? ''),
                    $this->cell($failure['field'] ?? ''),
                    $this->cell($failure['expected'] ?? ''),
                    $this->cell($failure['actual'] ?? ''),
                );
            }
        }

        $lines[] = '';

        $directory = dirname($path);

        if (! is_dir($directory)) {
            mkdir($directory, 0775, true);
        }

        file_put_contents($path, implode("\n", $lines));
    }

    private function cell(mixed $value): string
    {
        if ($value === null) {
            return '-';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return str_replace('|', '\\|', (string) $value);
    }

    private function resolvePath(string $path): string
    {
        if (preg_match('/^(?:[A-Za-z]:[\\\\\/]|\/)/', $path) === 1) {
            return $path;
        }

        return base_path($path);
    }

    private function readJson(string $path): mixed
    {
        if (! is_file($path)) {
            return null;
        }

        try {
            return json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
    }
}
