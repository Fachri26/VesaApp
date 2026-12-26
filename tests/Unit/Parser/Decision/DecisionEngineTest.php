<?php

namespace Tests\Unit\Parser\Decision;

use App\Models\Client;
use App\Services\Parser\Ai\ParseResultSchema;
use App\Services\Parser\Decision\ConflictDetection;
use App\Services\Parser\Decision\Decision;
use App\Services\Parser\Decision\DecisionEngine;
use App\Services\Parser\Decision\ParsedEntry;
use App\Services\Parser\Decision\SimilarityDetector;
use App\Services\Parser\Time\ConversationContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DecisionEngineTest extends TestCase
{
    use RefreshDatabase;

    private DecisionEngine $engine;

    protected function setUp(): void
    {
        parent::setUp();

        $this->engine = new DecisionEngine;
    }

    public function test_clear_schedule_with_header_saves_directly(): void
    {
        $this->client('Bu Contoh');
        $this->insertPrayer('2026-12-23', 'ashar', '2026-12-23 08:22:00+00');

        $entry = $this->scheduleEntry([
            'klien' => ['nama_mentah' => 'Bu Contoh'],
            'tanggal' => ['teks' => 'Rabu', 'bubble_index' => 0],
            'waktu' => ['penanda_salat' => 'ashar', 'keterangan' => 'setelah', 'bubble_index' => 0],
            'masalah' => 'servis laptop',
            'pekerjaan' => 'laptop_komputer',
        ]);

        $decision = $this->engine->decide(ParsedEntry::single($entry), $this->ctx());

        $this->assertSame(Decision::OUTCOME_SIMPAN_LANGSUNG, $decision->outcome);
        $this->assertSame([], $decision->reasons);
        $this->assertSame([], $decision->questions);
        $this->assertSame('2026-12-23 08:52:00', $decision->entryDraft['starts_at']);
        $this->assertSame('2026-12-23', $decision->entryDraft['tanggal_wib']);
        $this->assertSame('Rabu, 23 Desember 2026', $decision->entryDraft['tanggal_lengkap_wib']);
        $this->assertSame('terjadwal', $decision->entryDraft['status']);
        $this->assertTrue($decision->entryDraft['time_exact']);
        $this->assertSame('laptop_komputer', $decision->entryDraft['job_type']);
    }

    public function test_headerless_schedule_always_asks_with_full_date_in_question(): void
    {
        $this->client('Bu Contoh');

        $entry = $this->scheduleEntry([
            'klien' => ['nama_mentah' => 'Bu Contoh'],
            'tanggal' => ['teks' => 'besok', 'bubble_index' => 0],
            'waktu' => ['teks' => 'jam 3', 'bubble_index' => 0],
        ]);

        $decision = $this->engine->decide(
            ParsedEntry::single($entry),
            $this->ctx(hasHeader: false, roles: [0 => 'tidak_diketahui']),
        );

        $this->assertSame(Decision::OUTCOME_TANYA, $decision->outcome);
        $this->assertContains('tanpa_header', $decision->reasons);
        $this->assertNotEmpty($decision->questions);
        $this->assertStringContainsString('Rabu, 23 Desember 2026', $decision->questions[0]->text);
    }

    public function test_small_talk_has_no_entry_and_cancelled_conversation_is_not_agreed(): void
    {
        $smallTalk = $this->entry('tidak_ada');
        $decision = $this->engine->decide(ParsedEntry::single($smallTalk), $this->ctx());

        $this->assertSame(Decision::OUTCOME_TIDAK_ADA, $decision->outcome);
        $this->assertNull($decision->entryDraft);
        $this->assertSame('tidak ada jadwal atau pengeluaran yang terdeteksi', $decision->message);

        $batal = $this->entry('batal');
        $cancelled = $this->engine->decide(ParsedEntry::single($batal), $this->ctx());

        $this->assertSame(Decision::OUTCOME_BELUM_SEPAKAT, $cancelled->outcome);
        $this->assertNull($cancelled->entryDraft);
    }

    public function test_last_agreement_ashar_wins_over_zuhur(): void
    {
        $this->client('Bu Contoh');
        $this->insertPrayer('2026-12-23', 'zuhur', '2026-12-23 04:56:00+00');
        $this->insertPrayer('2026-12-23', 'ashar', '2026-12-23 08:22:00+00');

        $entry = $this->scheduleEntry([
            'klien' => ['nama_mentah' => 'Bu Contoh'],
            'tanggal' => ['teks' => 'Rabu', 'bubble_index' => 0],
            'waktu' => ['penanda_salat' => 'ashar', 'keterangan' => 'habis', 'bubble_index' => 0],
        ]);

        $decision = $this->engine->decide(ParsedEntry::single($entry), $this->ctx());

        $this->assertSame(Decision::OUTCOME_SIMPAN_LANGSUNG, $decision->outcome);
        $this->assertSame('2026-12-23 08:52:00', $decision->entryDraft['starts_at']);
    }

    public function test_two_different_entries_ask_which_entry(): void
    {
        $this->client('Bu Contoh');

        $first = $this->scheduleEntry([
            'klien' => ['nama_mentah' => 'Bu Contoh'],
            'tanggal' => ['teks' => 'besok', 'bubble_index' => 0],
            'waktu' => ['teks' => 'jam 3', 'bubble_index' => 0],
        ]);
        $second = $this->expenseEntry([
            'klien' => ['nama_mentah' => 'Bu Contoh'],
            'nominal' => ['teks' => '250rb', 'bubble_index' => 0],
        ]);

        $decision = $this->engine->decide(new ParsedEntry([$first, $second]), $this->ctx());

        $this->assertSame(Decision::OUTCOME_TANYA, $decision->outcome);
        $this->assertNull($decision->entryDraft);
        $this->assertContains('lebih_dari_satu_entri', $decision->reasons);
        $this->assertSame('entri', $decision->questions[0]->field);
        $this->assertCount(2, $decision->questions[0]->buttons);
    }

    public function test_five_reasons_produce_three_questions_with_client_first_and_safe_callbacks(): void
    {
        $entry = $this->scheduleEntry([
            'klien' => ['nama_mentah' => 'Ibu Misterius'],
            'tanggal' => ['teks' => 'kemarin', 'bubble_index' => 0],
            'waktu' => ['teks' => 'jam 7', 'bubble_index' => 0],
            'keyakinan' => ['jenis' => 0.2],
        ]);

        $decision = $this->engine->decide(
            ParsedEntry::single($entry, conversationAmbiguities: ['date_order']),
            $this->ctx(hasHeader: false, roles: [0 => 'tidak_diketahui']),
        );

        $this->assertSame(Decision::OUTCOME_TANYA, $decision->outcome);
        $this->assertGreaterThanOrEqual(5, count($decision->reasons));
        $this->assertCount(3, $decision->questions);
        $this->assertSame('klien', $decision->questions[0]->field);
        $this->assertSame('klien_tidak_dikenal', $decision->reasons[0]);

        foreach ($decision->questions as $question) {
            $this->assertNotSame([], $question->buttons);

            foreach ($question->buttons as $button) {
                $this->assertLessThanOrEqual(64, strlen($button['callback_data']));
                $this->assertStringStartsWith('c:', $button['callback_data']);
            }
        }
    }

    public function test_clear_expense_saves_directly_with_integer_amount(): void
    {
        $this->client('Bu Contoh');

        $entry = $this->expenseEntry([
            'klien' => ['nama_mentah' => 'Bu Contoh'],
            'nominal' => ['teks' => '250rb', 'bubble_index' => 0],
            'kategori' => 'sparepart',
            'nama_barang' => 'ram',
            'status_bayar' => 'sudah',
        ]);

        $decision = $this->engine->decide(ParsedEntry::single($entry), $this->ctx());

        $this->assertSame(Decision::OUTCOME_SIMPAN_LANGSUNG, $decision->outcome);
        $this->assertSame(250000, $decision->entryDraft['amount']);
        $this->assertIsInt($decision->entryDraft['amount']);
        $this->assertSame('sparepart', $decision->entryDraft['category']);
        $this->assertSame('ram', $decision->entryDraft['item_name']);
        $this->assertSame('sudah', $decision->entryDraft['payment_status']);
        $this->assertSame('2026-12-22', $decision->entryDraft['tanggal_wib']);
    }

    public function test_expense_without_nominal_asks_nominal_instead_of_rejecting(): void
    {
        $this->client('Bu Contoh');

        $entry = $this->expenseEntry([
            'klien' => ['nama_mentah' => 'Bu Contoh'],
            'nominal' => ['teks' => null, 'bubble_index' => null],
            'kategori' => 'sparepart',
            'nama_barang' => 'keyboard',
        ]);

        $decision = $this->engine->decide(ParsedEntry::single($entry), $this->ctx());

        $this->assertSame(Decision::OUTCOME_TANYA, $decision->outcome);
        $this->assertContains('nominal_tidak_disebut', $decision->reasons);
        $this->assertNull($decision->entryDraft['amount']);
        $this->assertSame('nominal', $decision->questions[0]->field);
    }

    public function test_expense_above_threshold_asks_confirmation_with_formatted_amount(): void
    {
        $this->client('Bu Contoh');

        $entry = $this->expenseEntry([
            'klien' => ['nama_mentah' => 'Bu Contoh'],
            'nominal' => ['teks' => '1,5jt', 'bubble_index' => 0],
        ]);

        $decision = $this->engine->decide(ParsedEntry::single($entry), $this->ctx());

        $this->assertSame(Decision::OUTCOME_TANYA, $decision->outcome);
        $this->assertContains('di_atas_ambang', $decision->reasons);
        $this->assertSame(1500000, $decision->entryDraft['amount']);
        $this->assertStringContainsString('Rp1.500.000', $decision->questions[0]->text);
    }

    public function test_expense_without_client_saves_without_client_reference(): void
    {
        $entry = $this->expenseEntry([
            'klien' => ['placeholder' => null, 'nama_mentah' => null],
            'nominal' => ['teks' => '150rb', 'bubble_index' => 0],
            'status_bayar' => 'belum',
        ]);

        $decision = $this->engine->decide(ParsedEntry::single($entry), $this->ctx());

        $this->assertSame(Decision::OUTCOME_SIMPAN_LANGSUNG, $decision->outcome);
        $this->assertSame(150000, $decision->entryDraft['amount']);
        $this->assertNull($decision->entryDraft['client_id']);
        $this->assertSame('belum', $decision->entryDraft['payment_status']);
    }

    public function test_headerless_clear_expense_from_technician_saves_but_client_role_asks(): void
    {
        $this->client('Bu Contoh');

        $entry = $this->expenseEntry([
            'klien' => ['nama_mentah' => 'Bu Contoh'],
            'nominal' => ['teks' => '150rb', 'bubble_index' => 0],
            'status_bayar' => 'belum',
        ]);

        $own = $this->engine->decide(
            ParsedEntry::single($entry),
            $this->ctx(hasHeader: false, roles: [0 => 'tidak_diketahui']),
        );
        $this->assertSame(Decision::OUTCOME_SIMPAN_LANGSUNG, $own->outcome);
        $this->assertSame(150000, $own->entryDraft['amount']);
        $this->assertSame('belum', $own->entryDraft['payment_status']);

        $fromClient = $this->engine->decide(
            ParsedEntry::single($entry),
            $this->ctx(hasHeader: false, roles: [0 => 'klien']),
        );
        $this->assertSame(Decision::OUTCOME_TANYA, $fromClient->outcome);
        $this->assertContains('tanpa_header', $fromClient->reasons);
    }

    public function test_multiple_open_jobs_without_job_type_ask_which_job(): void
    {
        $client = $this->client('Bu Contoh');
        $this->insertSchedule($client, 'laptop_komputer', 'terjadwal');
        $this->insertSchedule($client, 'cctv', 'tentatif');

        $entry = $this->scheduleEntry([
            'klien' => ['nama_mentah' => 'Bu Contoh'],
            'tanggal' => ['teks' => 'besok', 'bubble_index' => 0],
            'waktu' => ['teks' => 'jam 3', 'bubble_index' => 0],
            'pekerjaan' => null,
        ]);

        $decision = $this->engine->decide(ParsedEntry::single($entry), $this->ctx());

        $this->assertSame(Decision::OUTCOME_TANYA, $decision->outcome);
        $this->assertContains('pekerjaan_perlu_dipilih', $decision->reasons);
        $this->assertSame('pekerjaan', $decision->questions[0]->field);
        $this->assertCount(2, $decision->questions[0]->buttons);
    }

    public function test_similarity_detector_hook_forces_question_with_kind(): void
    {
        $this->client('Bu Contoh');

        $detector = new class implements SimilarityDetector
        {
            public function detect(array $entryDraft, array $entry, ConversationContext $ctx): ?ConflictDetection
            {
                return new ConflictDetection('K7', 'bentrok');
            }
        };

        $entry = $this->scheduleEntry([
            'klien' => ['nama_mentah' => 'Bu Contoh'],
            'tanggal' => ['teks' => 'besok', 'bubble_index' => 0],
            'waktu' => ['teks' => 'jam 3', 'bubble_index' => 0],
        ]);

        $decision = $this->engine->decide(
            ParsedEntry::single($entry),
            $this->ctx(detector: $detector),
        );

        $this->assertSame(Decision::OUTCOME_TANYA, $decision->outcome);
        $this->assertSame('K7', $decision->kind);
        $this->assertContains('bentrok', $decision->reasons);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function scheduleEntry(array $overrides = []): array
    {
        $entry = (new ParseResultSchema)->emptyEntry('jadwal');
        $entry['keyakinan']['jenis'] = 0.95;
        $entry['keyakinan']['keseluruhan'] = 0.9;

        return array_replace_recursive($entry, $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function expenseEntry(array $overrides = []): array
    {
        $entry = (new ParseResultSchema)->emptyEntry('pengeluaran');
        $entry['keyakinan']['jenis'] = 0.95;
        $entry['keyakinan']['keseluruhan'] = 0.9;

        return array_replace_recursive($entry, $overrides);
    }

    /**
     * @return array<string, mixed>
     */
    private function entry(string $jenis): array
    {
        $entry = (new ParseResultSchema)->emptyEntry($jenis);
        $entry['keyakinan']['jenis'] = 0.95;
        $entry['keyakinan']['keseluruhan'] = 0.9;

        return $entry;
    }

    private function ctx(
        string $receivedAtWib = '2026-12-22 09:00:00',
        array $bubbleDates = [0 => '2026-12-22'],
        bool $hasHeader = true,
        array $roles = [0 => 'teknisi'],
        ?SimilarityDetector $detector = null,
    ): ConversationContext {
        $received = CarbonImmutable::parse($receivedAtWib, 'Asia/Jakarta');

        return new ConversationContext(
            $bubbleDates,
            $received,
            $received->startOfDay(),
            $hasHeader,
            $roles,
            $detector,
        );
    }

    private function client(string $name): Client
    {
        return Client::query()->create([
            'type' => 'perorangan',
            'name' => $name,
            'default_due_days' => 7,
            'merged_into_id' => null,
            'archived_at' => null,
        ]);
    }

    private function insertPrayer(string $date, string $name, string $atUtc): void
    {
        DB::table('prayer_times')->insert([
            'date' => $date,
            'name' => $name,
            'at' => $atUtc,
        ]);
    }

    private function insertSchedule(Client $client, string $jobType, string $status): void
    {
        static $sequence = 1;

        DB::table('schedules')->insert([
            'code' => 'J-'.($sequence++),
            'client_id' => $client->id,
            'job_type' => $jobType,
            'starts_at' => '2026-12-23 08:00:00+00',
            'duration_min' => 60,
            'time_exact' => true,
            'status' => $status,
            'version' => 1,
            'reminder_enabled' => true,
        ]);
    }
}
