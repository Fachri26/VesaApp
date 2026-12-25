<?php

namespace Tests\Feature\Acceptance\F1;

use App\Console\Commands\EvalParserCommand;
use App\Services\Parser\Decision\ConflictDetection;
use App\Services\Parser\Decision\Decision;
use App\Services\Parser\Decision\SimilarityDetector;
use App\Services\Parser\Header\ConversationHeaderParser;
use App\Services\Parser\Header\HeaderContext;
use App\Services\Parser\Text\MaskContext;
use App\Services\Parser\Text\Masker;
use App\Services\Parser\Time\ConversationContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('acceptance-f1')]
class ParserAcceptanceTest extends TestCase
{
    use F1AcceptanceHelpers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedReferenceData();
    }

    protected function tearDown(): void
    {
        $this->unfreeze();
        parent::tearDown();
    }

    public function test_clear_schedule_with_header_is_direct_save(): void
    {
        $raw = '[22/12, 09:00] Teknisi: Rabu, abis ashar saya ke rumah Bu Contoh, servis laptop';
        $result = $this->decide($raw, [
            $this->aiEntry('jadwal', [
                'klien' => ['nama_mentah' => 'Bu Contoh'],
                'tanggal' => ['teks' => 'Rabu', 'bubble_index' => 0],
                'waktu' => ['penanda_salat' => 'ashar', 'keterangan' => 'setelah', 'bubble_index' => 0],
                'masalah' => 'servis laptop',
                'pekerjaan' => 'laptop_komputer',
            ]),
        ], '2026-12-22 09:00:00');

        $decision = $result['decision'];
        $this->assertSame(Decision::OUTCOME_SIMPAN_LANGSUNG, $decision->outcome);
        $this->assertIsArray($decision->entryDraft);
        $this->assertSame('2026-12-23', $decision->entryDraft['tanggal_wib']);
        $this->assertSame('2026-12-23 08:51:00', $decision->entryDraft['starts_at']);
        $this->assertSame('Rabu, 23 Desember 2026', $decision->entryDraft['tanggal_lengkap_wib']);
        $this->assertSame('Bu Contoh', $this->clientName((int) $decision->entryDraft['client_id']));
        $this->assertSame('terjadwal', $decision->entryDraft['status']);
    }

    public function test_rabu_abis_zuhur_then_abis_ashar_uses_ashar(): void
    {
        $raw = "[22/12, 09:00] Teknisi: Rabu, abis zuhur saya ke rumah Bu Contoh, servis laptop\n[22/12, 09:01] Teknisi: eh abis ashar aja";
        $zuhur = $this->decide($raw, [
            $this->aiEntry('jadwal', [
                'klien' => ['nama_mentah' => 'Bu Contoh'],
                'tanggal' => ['teks' => 'Rabu', 'bubble_index' => 0],
                'waktu' => ['penanda_salat' => 'zuhur', 'keterangan' => 'setelah', 'bubble_index' => 0],
                'masalah' => 'servis laptop',
                'pekerjaan' => 'laptop_komputer',
            ]),
        ], '2026-12-22 09:00:00')['decision'];

        $this->assertSame('2026-12-23 05:24:00', $zuhur->entryDraft['starts_at'] ?? null);

        $ashar = $this->decide($raw, [
            $this->aiEntry('jadwal', [
                'klien' => ['nama_mentah' => 'Bu Contoh'],
                'tanggal' => ['teks' => 'Rabu', 'bubble_index' => 0],
                'waktu' => ['penanda_salat' => 'ashar', 'keterangan' => 'setelah', 'bubble_index' => 1],
                'masalah' => 'servis laptop',
                'pekerjaan' => 'laptop_komputer',
            ]),
        ], '2026-12-22 09:00:00')['decision'];

        $this->assertSame('2026-12-23', $ashar->entryDraft['tanggal_wib'] ?? null);
        $this->assertSame('2026-12-23 08:51:00', $ashar->entryDraft['starts_at'] ?? null);
    }

    public function test_hours_1_to_6_are_afternoon_and_setengah_2_is_1330(): void
    {
        $cases = [
            'jam 1' => '2026-12-23 06:00:00',
            'jam 3' => '2026-12-23 08:00:00',
            'jam 6' => '2026-12-23 11:00:00',
            'setengah 2' => '2026-12-23 06:30:00',
            'jam 10' => '2026-12-23 03:00:00',
            'jam 11' => '2026-12-23 04:00:00',
            'jam 12' => '2026-12-23 05:00:00',
        ];

        foreach ($cases as $teks => $expectedUtc) {
            $raw = "[22/12, 09:00] Teknisi: besok {$teks} servis laptop Bu Contoh";
            $decision = $this->decide($raw, [
                $this->aiEntry('jadwal', [
                    'klien' => ['nama_mentah' => 'Bu Contoh'],
                    'tanggal' => ['teks' => 'besok', 'bubble_index' => 0],
                    'waktu' => ['teks' => $teks, 'bubble_index' => 0],
                    'masalah' => 'servis laptop',
                    'pekerjaan' => 'laptop_komputer',
                ]),
            ], '2026-12-22 09:00:00')['decision'];

            $this->assertSame(Decision::OUTCOME_SIMPAN_LANGSUNG, $decision->outcome, $teks);
            $this->assertSame($expectedUtc, $decision->entryDraft['starts_at'] ?? null, $teks);
        }
    }

    public function test_ambiguous_time_asks_question(): void
    {
        $raw = '[22/12, 09:00] Teknisi: besok jam 7 servis laptop Bu Contoh';
        $decision = $this->decide($raw, [
            $this->aiEntry('jadwal', [
                'klien' => ['nama_mentah' => 'Bu Contoh'],
                'tanggal' => ['teks' => 'besok', 'bubble_index' => 0],
                'waktu' => ['teks' => 'jam 7', 'bubble_index' => 0],
                'masalah' => 'servis laptop',
                'pekerjaan' => 'laptop_komputer',
            ]),
        ], '2026-12-22 09:00:00')['decision'];

        $this->assertSame(Decision::OUTCOME_TANYA, $decision->outcome);
        $this->assertContains('jam_pagi_atau_malam', $decision->reasons);
        $this->assertNotEmpty($decision->questions);

        foreach ($decision->questions as $question) {
            foreach ($question->buttons as $button) {
                $this->assertLessThanOrEqual(64, strlen($button['callback_data']));
            }
        }
    }

    public function test_250rb_and_1_5jt_normalize_and_siang_is_tentative(): void
    {
        $ram = $this->decide('[23/12, 10:00] Teknisi: beli ram 250rb buat Bu Contoh', [
            $this->aiEntry('pengeluaran', [
                'klien' => ['nama_mentah' => 'Bu Contoh'],
                'nominal' => ['teks' => '250rb', 'bubble_index' => 0],
                'kategori' => 'sparepart',
                'nama_barang' => 'ram',
            ]),
        ], '2026-12-23 10:00:00')['decision'];

        $this->assertSame(250_000, $ram->entryDraft['amount'] ?? null);
        $this->assertSame('sparepart', $ram->entryDraft['category'] ?? null);
        $this->assertSame('ram', $ram->entryDraft['item_name'] ?? null);
        $this->assertSame('2026-12-23', $ram->entryDraft['tanggal_wib'] ?? null);

        $keyboard = $this->decide('[23/12, 10:00] Teknisi: beli keyboard 1,5jt buat Pak Andi', [
            $this->aiEntry('pengeluaran', [
                'klien' => ['nama_mentah' => 'Pak Andi'],
                'nominal' => ['teks' => '1,5jt', 'bubble_index' => 0],
                'kategori' => 'sparepart',
                'nama_barang' => 'keyboard',
            ]),
        ], '2026-12-23 10:00:00')['decision'];

        $this->assertSame(1_500_000, $keyboard->entryDraft['amount'] ?? null);
        $this->assertContains('di_atas_ambang', $keyboard->reasons);

        $siang = $this->decide('[22/12, 09:00] Teknisi: besok siang servis listrik Bu Contoh', [
            $this->aiEntry('jadwal', [
                'klien' => ['nama_mentah' => 'Bu Contoh'],
                'tanggal' => ['teks' => 'besok', 'bubble_index' => 0],
                'waktu' => ['teks' => 'siang', 'bubble_index' => 0],
                'masalah' => 'servis listrik',
                'pekerjaan' => 'listrik_jaringan',
            ]),
        ], '2026-12-22 09:00:00')['decision'];

        $this->assertSame('tentatif', $siang->entryDraft['status'] ?? null);
        $this->assertFalse($siang->entryDraft['time_exact'] ?? true);
        $this->assertTrue($siang->entryDraft['tentative'] ?? false);
        $this->assertSame('2026-12-23 04:00:00', $siang->entryDraft['starts_at'] ?? null);
        $this->assertSame('2026-12-23 08:00:00', $siang->entryDraft['window_end'] ?? null);
    }

    public function test_no_agreement_and_small_talk_do_not_create_schedule(): void
    {
        $cancelled = $this->decide('[22/12, 09:00] Teknisi: jadwal servis laptop belum jadi', [
            $this->aiEntry('batal'),
        ], '2026-12-22 09:00:00')['decision'];

        $this->assertSame(Decision::OUTCOME_BELUM_SEPAKAT, $cancelled->outcome);
        $this->assertNull($cancelled->entryDraft);
        $this->assertStringContainsString('belum sepakat', (string) $cancelled->message);

        $smallTalk = $this->decide('[22/12, 09:00] Teknisi: halo, makasih ya infonya', [
            $this->aiEntry('tidak_ada'),
        ], '2026-12-22 09:00:00')['decision'];

        $this->assertSame(Decision::OUTCOME_TIDAK_ADA, $smallTalk->outcome);
        $this->assertNull($smallTalk->entryDraft);
        $this->assertSame('tidak ada jadwal atau pengeluaran yang terdeteksi', $smallTalk->message);
        $this->assertDatabaseCount('schedules', 0);
    }

    public function test_similarity_hook_is_noop_without_blocking_clear_flow(): void
    {
        $raw = '[22/12, 09:00] Teknisi: besok jam 3 servis laptop Bu Contoh';
        $entries = [
            $this->aiEntry('jadwal', [
                'klien' => ['nama_mentah' => 'Bu Contoh'],
                'tanggal' => ['teks' => 'besok', 'bubble_index' => 0],
                'waktu' => ['teks' => 'jam 3', 'bubble_index' => 0],
                'masalah' => 'servis laptop',
                'pekerjaan' => 'laptop_komputer',
            ]),
        ];

        $clear = $this->decide($raw, $entries, '2026-12-22 09:00:00')['decision'];
        $this->assertSame(Decision::OUTCOME_SIMPAN_LANGSUNG, $clear->outcome);

        $detector = new class implements SimilarityDetector
        {
            public function detect(array $entryDraft, array $entry, ConversationContext $ctx): ?ConflictDetection
            {
                return new ConflictDetection('mirip', 'mirip');
            }
        };

        $hook = $this->decide($raw, $entries, '2026-12-22 09:00:00', ['Teknisi'], $detector)['decision'];
        $this->assertSame(Decision::OUTCOME_TANYA, $hook->outcome);
        $this->assertSame('mirip', $hook->kind);
        $this->assertContains('mirip', $hook->reasons);
    }

    public function test_eval_fixtures_are_disjoint_from_few_shot_and_locked(): void
    {
        $manifest = json_decode(
            (string) file_get_contents(base_path('tests/Fixtures/parser/eval/manifest.json')),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        foreach ($manifest['files'] as $file => $expectedHash) {
            $this->assertFileExists(base_path($file));
            $this->assertSame($expectedHash, hash_file('sha256', base_path($file)), $file);
        }

        $cases = json_decode(
            (string) file_get_contents(base_path('tests/Fixtures/parser/eval/cases.json')),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $responses = json_decode(
            (string) file_get_contents(base_path('tests/Fixtures/parser/ai_responses/eval.json')),
            true,
            512,
            JSON_THROW_ON_ERROR,
        )['responses'];
        $fewShot = json_decode(
            (string) file_get_contents(base_path('resources/prompts/parser/few_shot.json')),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        $fewShotInputs = array_map(
            static fn (array $item): string => trim((string) ($item['input'] ?? '')),
            $fewShot,
        );
        $evalInputs = array_map(
            static fn (array $case): string => trim((string) ($case['input'] ?? '')),
            $cases,
        );
        $this->assertSame([], array_values(array_intersect($evalInputs, $fewShotInputs)));

        $fewShotOutputs = array_map(
            static fn (array $item): string => json_encode($item['output'] ?? null, JSON_THROW_ON_ERROR),
            $fewShot,
        );
        $evalOutputs = array_map(
            static fn (array $response): string => json_encode(
                is_string($response) ? json_decode($response, true, 512, JSON_THROW_ON_ERROR) : $response,
                JSON_THROW_ON_ERROR,
            ),
            array_values($responses),
        );
        $this->assertSame([], array_values(array_intersect($evalOutputs, $fewShotOutputs)));

        $headers = app(ConversationHeaderParser::class);
        $masker = app(Masker::class);
        $fewShotKeys = [];

        foreach ($fewShot as $item) {
            $text = trim((string) ($item['input'] ?? ''));
            $fewShotKeys[] = hash('sha256', $text);

            $conversation = $headers->parse($text, new HeaderContext(
                CarbonImmutable::parse('2026-12-22 09:00:00', 'Asia/Jakarta')->setTimezone('UTC'),
                ['Teknisi'],
            ));
            $masked = $masker->maskForAi($conversation, new MaskContext);
            $fewShotKeys[] = hash('sha256', trim($masked->aiText));
        }

        $evalKeys = [];

        foreach ($cases as $case) {
            $receivedAt = CarbonImmutable::parse((string) $case['received_at'])->setTimezone('UTC');
            $conversation = $headers->parse(
                (string) $case['input'],
                new HeaderContext($receivedAt, (array) ($case['technician_names'] ?? [])),
            );
            $masked = $masker->maskForAi($conversation, new MaskContext);
            $evalKeys[] = hash('sha256', trim($masked->aiText));
        }

        $this->assertSame([], array_values(array_intersect($fewShotKeys, $evalKeys)));
        $this->assertCount(count($cases), array_keys($responses));

        foreach (array_keys($responses) as $key) {
            $this->assertContains($key, $evalKeys);
        }
    }

    public function test_parser_eval_report_has_field_accuracy_n_failures_and_branch_ids(): void
    {
        $reportPath = storage_path('framework/testing/f1-report-'.bin2hex(random_bytes(4)).'.md');
        $this->artisan('parser:eval', ['--report' => $reportPath])->assertSuccessful();

        $report = (string) file_get_contents($reportPath);
        @unlink($reportPath);

        foreach (['tanggal', 'jam', 'nominal', 'klien', 'masalah', 'kategori'] as $field) {
            $this->assertMatchesRegularExpression(
                '/\| '.preg_quote($field, '/').' \| 30 \| 30 \| 100\.0% \|/',
                $report,
            );
        }

        $this->assertStringContainsString('Jumlah kasus: n = 30.', $report);
        $this->assertStringContainsString('Tidak ada kegagalan pada set uji ini.', $report);
        $this->assertStringContainsString('## Cakupan cabang IMG-2', $report);

        foreach (EvalParserCommand::BRANCH_COVERAGE as $testId) {
            $this->assertStringContainsString($testId, $report);
        }

        $this->assertStringContainsString(
            'ParserAcceptanceTest::test_eval_fixtures_are_disjoint_from_few_shot_and_locked',
            $report,
        );
    }

    private function clientName(int $id): ?string
    {
        return DB::table('clients')->where('id', $id)->value('name');
    }
}
