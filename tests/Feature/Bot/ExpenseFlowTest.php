<?php

namespace Tests\Feature\Bot;

use App\Enums\ExpenseStatus;
use App\Jobs\ProcessCallbackQuery;
use App\Models\Client;
use App\Models\Expense;
use App\Models\IncomingMessage;
use App\Models\Schedule;
use App\Services\Messaging\Outbox;
use App\Services\Parser\Ai\AiParser;
use App\Services\Parser\Ai\FakeAiParser;
use App\Services\Parser\Ai\ParseResultSchema;
use App\Services\Parser\Header\ConversationHeaderParser;
use App\Services\Parser\Header\HeaderContext;
use App\Services\Parser\Text\MaskContext;
use App\Services\Parser\Text\Masker;
use App\Services\Settings\SettingsRepository;
use App\Services\Telegram\ConfirmationService;
use App\Services\Telegram\MessageProcessor;
use Carbon\CarbonImmutable;
use Database\Seeders\ExpenseCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ExpenseFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->seed(ExpenseCategorySeeder::class);
        app(SettingsRepository::class)->seedDefaults();

        DB::table('settings')->updateOrInsert(
            ['key' => 'parser.technician_names'],
            ['value' => json_encode(['Teknisi'], JSON_THROW_ON_ERROR)],
        );

        Carbon::setTestNow(CarbonImmutable::parse('2026-12-24 10:00:00', 'Asia/Jakarta'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_acceptance_1_ram_expense_from_technician_saves_and_replies_with_code_and_amount(): void
    {
        $client = $this->client('Bu X');
        $raw = '[12/24, 10:00] Teknisi: beli ram 250rb buat Bu X';

        $this->bindAi([
            $raw => $this->expenseEntry([
                'klien' => ['placeholder' => 'KLIEN-DIKENAL-1', 'nama_mentah' => null],
                'nominal' => ['teks' => '250rb', 'bubble_index' => 0],
                'kategori' => 'sparepart',
                'nama_barang' => 'ram',
            ]),
        ]);

        $message = $this->incoming(['raw_text' => $raw]);
        $this->process($message);

        $this->assertSame('selesai', $message->fresh()->status->value);

        $expense = Expense::query()->sole();
        $this->assertMatchesRegularExpression('/^P-\d+$/', $expense->code);
        $this->assertSame(250_000, $expense->amount);
        $this->assertIsInt($expense->amount);
        $this->assertSame('sparepart', $expense->category?->name);
        $this->assertSame('ram', $expense->item_name);
        $this->assertSame(ExpenseStatus::SudahDibayar, $expense->status);
        $this->assertSame('2026-12-24', $expense->spent_on->toDateString());
        $this->assertSame($expense->spent_on->toDateString(), $expense->paid_on?->toDateString());
        $this->assertSame($client->id, $expense->client_id);
        $this->assertNull($expense->schedule_id);
        $this->assertNotNull($expense->parse_result_id);
        $this->assertSame(1, $expense->version);

        $this->assertSame(
            1,
            DB::table('audit_logs')->where('entry_type', 'expense')->where('entry_id', $expense->id)->count(),
        );
        $this->assertSame(
            1,
            DB::table('entry_versions')->where('entry_type', 'expense')->where('entry_id', $expense->id)->count(),
        );

        $reply = $this->outboundPayload("entry:{$message->update_id}:reply");
        $this->assertStringContainsString($expense->code, $reply['text']);
        $this->assertStringContainsString('Rp 250.000', $reply['text']);
        $this->assertStringContainsString('kategori sparepart', $reply['text']);
        $this->assertStringContainsString('Bu X', $reply['text']);
        $this->assertSame([
            "p:{$expense->id}:batal:1",
            "p:{$expense->id}:ubah:1",
            "p:{$expense->id}:replay:1",
        ], array_column($reply['buttons'][0], 'callback_data'));
        $this->assertStringNotContainsString('c:', json_encode($reply['buttons'], JSON_THROW_ON_ERROR));

        $storedResult = (string) DB::table('parse_results')->where('id', $expense->parse_result_id)->value('result');
        $this->assertStringNotContainsString('Bu X', $storedResult);
        $this->assertStringContainsString('KLIEN-DIKENAL-1', $storedResult);
    }

    public function test_unknown_client_requires_confirmation_without_saving_expense(): void
    {
        $raw = '[12/24, 10:00] Teknisi: beli ram 250rb buat Bu Baru';

        $this->bindAi([
            $raw => $this->expenseEntry([
                'klien' => ['placeholder' => null, 'nama_mentah' => 'Bu Baru'],
                'nominal' => ['teks' => '250rb', 'bubble_index' => 0],
                'kategori' => 'sparepart',
                'nama_barang' => 'ram',
            ]),
        ]);

        $message = $this->incoming(['raw_text' => $raw]);
        $this->process($message);

        $this->assertDatabaseCount('expenses', 0);

        $confirmation = DB::table('pending_confirmations')->sole();
        $this->assertSame('menunggu', $confirmation->state);

        $question = $this->outboundPayload("confirm:{$confirmation->id}:question");
        $this->assertStringContainsString('Klien "Bu Baru" belum dikenal.', $question['text']);
        $this->assertStringContainsString(ConfirmationService::NOTICE, $question['text']);
        $this->assertSame(
            "c:{$confirmation->id}:pilih:baru",
            $question['buttons'][0][0]['callback_data'],
        );
    }

    public function test_acceptance_2_missing_nominal_asks_for_amount_without_saving_expense(): void
    {
        $this->client('Bu X');
        $raw = '[12/24, 10:00] Teknisi: beli keyboard buat Bu X';

        $this->bindAi([
            $raw => $this->expenseEntry([
                'klien' => ['placeholder' => 'KLIEN-DIKENAL-1', 'nama_mentah' => null],
                'nominal' => ['teks' => null, 'bubble_index' => null],
                'kategori' => 'sparepart',
                'nama_barang' => 'keyboard',
            ]),
        ]);

        $message = $this->incoming(['raw_text' => $raw]);
        $this->process($message);

        $this->assertDatabaseCount('expenses', 0);
        $this->assertDatabaseCount('schedules', 0);

        $confirmation = DB::table('pending_confirmations')->sole();
        $this->assertSame('menunggu', $confirmation->state);

        $question = $this->outboundPayload("confirm:{$confirmation->id}:question");
        $this->assertStringContainsString('Berapa nominalnya?', $question['text']);
        $this->assertSame(
            1001,
            (int) DB::table('outbound_messages')
                ->where('idempotency_key', "confirm:{$confirmation->id}:question")
                ->value('chat_id'),
        );
    }

    public function test_acceptance_3_unpaid_expense_saves_belum_dibayar_without_paid_on(): void
    {
        $raw = '[12/24, 10:00] Teknisi: beli kabel 150rb belum bayar';

        $this->bindAi([
            $raw => $this->expenseEntry([
                'nominal' => ['teks' => '150rb', 'bubble_index' => 0],
                'kategori' => 'sparepart',
                'nama_barang' => 'kabel',
                'status_bayar' => 'belum',
            ]),
        ]);

        $message = $this->incoming(['raw_text' => $raw]);
        $this->process($message);

        $expense = Expense::query()->sole();
        $this->assertSame(ExpenseStatus::BelumDibayar, $expense->status);
        $this->assertSame(150_000, $expense->amount);
        $this->assertSame('2026-12-24', $expense->spent_on->toDateString());
        $this->assertNull($expense->paid_on);
        $this->assertNull($expense->client_id);
        $this->assertSame('kabel', $expense->item_name);

        $reply = $this->outboundPayload("entry:{$message->update_id}:reply");
        $this->assertStringContainsString($expense->code, $reply['text']);
        $this->assertStringContainsString('status belum dibayar', $reply['text']);
    }

    public function test_acceptance_3_above_threshold_requires_confirmation_before_saving(): void
    {
        $raw = '[12/24, 10:00] Teknisi: service motor 1,5jt';

        $this->bindAi([
            $raw => $this->expenseEntry([
                'nominal' => ['teks' => '1,5jt', 'bubble_index' => 0],
                'kategori' => 'lain-lain',
                'nama_barang' => 'service motor',
            ]),
        ]);

        $message = $this->incoming(['raw_text' => $raw]);
        $this->process($message);

        $this->assertDatabaseCount('expenses', 0);

        $confirmation = DB::table('pending_confirmations')->sole();
        $this->assertSame('menunggu', $confirmation->state);

        $question = $this->outboundPayload("confirm:{$confirmation->id}:question");
        $this->assertStringContainsString('Rp1.500.000', $question['text']);
        $this->assertStringContainsString('di atas Rp1.000.000', $question['text']);
        $this->assertStringContainsString(ConfirmationService::NOTICE, $question['text']);
        $this->assertSame(
            "c:{$confirmation->id}:pilih:ya",
            $question['buttons'][0][0]['callback_data'],
        );
    }

    public function test_acceptance_4_post_save_buttons_work_after_confirmation_answered_and_reject_stale_or_foreign(): void
    {
        $raw = '[12/24, 10:00] Teknisi: service motor 1,5jt';

        $this->bindAi([
            $raw => $this->expenseEntry([
                'nominal' => ['teks' => '1,5jt', 'bubble_index' => 0],
                'kategori' => 'lain-lain',
                'nama_barang' => 'service motor',
            ]),
        ]);

        $message = $this->incoming(['raw_text' => $raw]);
        $this->process($message);

        $confirmation = DB::table('pending_confirmations')->sole();

        $approve = $this->incoming([
            'update_type' => 'callback_query',
            'update_kind' => 'callback_query',
            'message_id' => 500,
            'callback_data' => "c:{$confirmation->id}:pilih:ya",
            'callback_query_id' => 'cbq-approve',
            'raw_text' => null,
        ]);
        $this->runCallback($approve->id);

        $this->assertSame('dijawab', DB::table('pending_confirmations')->where('id', $confirmation->id)->value('state'));
        $this->assertSame('Konfirmasi disimpan.', $this->answerText($approve->id));

        $expense = Expense::query()->sole();
        $this->assertSame(1_500_000, $expense->amount);
        $this->assertSame(ExpenseStatus::SudahDibayar, $expense->status);
        $this->assertSame($expense->spent_on->toDateString(), $expense->paid_on?->toDateString());
        $this->assertSame(1, $expense->version);
        $this->assertSame(
            'bot',
            DB::table('entry_versions')->where('entry_type', 'expense')->where('entry_id', $expense->id)->value('source'),
        );

        $editKey = "confirm:{$confirmation->id}:edit";
        $edit = $this->outboundPayload($editKey);
        $this->assertStringContainsString($expense->code, $edit['text']);
        $this->assertStringContainsString('Rp 1.500.000', $edit['text']);
        $this->assertSame([
            "p:{$expense->id}:batal:1",
            "p:{$expense->id}:ubah:1",
            "p:{$expense->id}:replay:1",
        ], array_column($edit['buttons'][0], 'callback_data'));

        DB::table('outbound_messages')
            ->where('idempotency_key', $editKey)
            ->update(['telegram_message_id' => 500]);

        $editCallback = $this->incoming([
            'update_type' => 'callback_query',
            'update_kind' => 'callback_query',
            'message_id' => 500,
            'callback_data' => "p:{$expense->id}:ubah:1",
            'callback_query_id' => 'cbq-ubah',
            'raw_text' => null,
        ]);
        $this->runCallback($editCallback->id);

        $this->assertSame('Silakan sebutkan perubahan.', $this->answerText($editCallback->id));
        $editPrompt = $this->outboundPayload("cb:ubah:{$editCallback->id}");
        $this->assertStringContainsString($expense->code, $editPrompt['text']);
        $this->assertSame(1, $expense->fresh()->version);

        $replayCallback = $this->incoming([
            'update_type' => 'callback_query',
            'update_kind' => 'callback_query',
            'message_id' => 500,
            'callback_data' => "p:{$expense->id}:replay:1",
            'callback_query_id' => 'cbq-replay',
            'raw_text' => null,
        ]);
        $this->runCallback($replayCallback->id);

        $this->assertSame('Fitur proses ulang belum tersedia.', $this->answerText($replayCallback->id));
        $this->assertNotSame(ConfirmationService::STALE_TEXT, $this->answerText($replayCallback->id));
        $this->assertFalse($expense->fresh()->trashed());

        $staleCallback = $this->incoming([
            'update_type' => 'callback_query',
            'update_kind' => 'callback_query',
            'message_id' => 500,
            'callback_data' => "p:{$expense->id}:batal:2",
            'callback_query_id' => 'cbq-stale',
            'raw_text' => null,
        ]);
        $this->runCallback($staleCallback->id);

        $this->assertSame(ConfirmationService::STALE_TEXT, $this->answerText($staleCallback->id));
        $this->assertFalse($expense->fresh()->trashed());
        $this->assertSame(1, $expense->fresh()->version);

        $foreignCallback = $this->incoming([
            'telegram_id' => 2002,
            'chat_id' => 2002,
            'update_type' => 'callback_query',
            'update_kind' => 'callback_query',
            'message_id' => 500,
            'callback_data' => "p:{$expense->id}:batal:1",
            'callback_query_id' => 'cbq-foreign',
            'raw_text' => null,
        ]);
        $this->runCallback($foreignCallback->id);

        $this->assertSame(ConfirmationService::STALE_TEXT, $this->answerText($foreignCallback->id));
        $this->assertFalse($expense->fresh()->trashed());

        $cancelCallback = $this->incoming([
            'update_type' => 'callback_query',
            'update_kind' => 'callback_query',
            'message_id' => 500,
            'callback_data' => "p:{$expense->id}:batal:1",
            'callback_query_id' => 'cbq-batal',
            'raw_text' => null,
        ]);
        $this->runCallback($cancelCallback->id);

        $this->assertSame('Pengeluaran dibatalkan.', $this->answerText($cancelCallback->id));

        $cancelled = Expense::withTrashed()->findOrFail($expense->id);
        $this->assertTrue($cancelled->trashed());
        $this->assertNotNull($cancelled->deleted_at);
        $this->assertSame(2, $cancelled->version);
        $this->assertSame(
            2,
            DB::table('entry_versions')->where('entry_type', 'expense')->where('entry_id', $expense->id)->count(),
        );
        $this->assertSame(
            2,
            DB::table('audit_logs')->where('entry_type', 'expense')->where('entry_id', $expense->id)->count(),
        );

        $cancelSummary = $this->outboundPayload("cb:edit:{$cancelCallback->id}");
        $this->assertSame("Pengeluaran {$expense->code} dibatalkan.", $cancelSummary['text']);

        $afterCancel = $this->incoming([
            'update_type' => 'callback_query',
            'update_kind' => 'callback_query',
            'message_id' => 500,
            'callback_data' => "p:{$expense->id}:batal:2",
            'callback_query_id' => 'cbq-after-cancel',
            'raw_text' => null,
        ]);
        $this->runCallback($afterCancel->id);

        $this->assertSame(ConfirmationService::STALE_TEXT, $this->answerText($afterCancel->id));
        $this->assertSame(2, Expense::withTrashed()->findOrFail($expense->id)->version);
    }

    public function test_expired_expense_confirmation_materializes_as_menunggu_konfirmasi(): void
    {
        $raw = '[12/24, 10:00] Teknisi: service motor 1,5jt';

        $this->bindAi([
            $raw => $this->expenseEntry([
                'nominal' => ['teks' => '1,5jt', 'bubble_index' => 0],
                'kategori' => 'lain-lain',
                'nama_barang' => 'service motor',
            ]),
        ]);

        $message = $this->incoming(['raw_text' => $raw]);
        $this->process($message);

        $confirmation = DB::table('pending_confirmations')->sole();
        $this->assertSame('menunggu', $confirmation->state);

        Carbon::setTestNow(CarbonImmutable::parse('2026-12-24 21:59:00', 'Asia/Jakarta'));
        $this->artisan('confirm:expire')->assertSuccessful();
        $this->assertSame('menunggu', DB::table('pending_confirmations')->where('id', $confirmation->id)->value('state'));
        $this->assertDatabaseCount('expenses', 0);

        Carbon::setTestNow(CarbonImmutable::parse('2026-12-24 22:01:00', 'Asia/Jakarta'));
        $this->artisan('confirm:expire')->assertSuccessful();

        $expired = DB::table('pending_confirmations')->where('id', $confirmation->id)->first();
        $this->assertSame('kedaluwarsa', $expired->state);
        $this->assertNotNull($expired->closed_at);

        $expense = Expense::query()->sole();
        $this->assertSame(ExpenseStatus::MenungguKonfirmasi, $expense->status);
        $this->assertNull($expense->paid_on);
        $this->assertSame(1_500_000, $expense->amount);
        $this->assertSame('2026-12-24', $expense->spent_on->toDateString());
        $this->assertSame((int) $confirmation->parse_result_id, $expense->parse_result_id);
        $this->assertSame(1, $expense->version);

        $version = DB::table('entry_versions')
            ->where('entry_type', 'expense')
            ->where('entry_id', $expense->id)
            ->first();
        $this->assertSame('system', $version->source);
        $audit = DB::table('audit_logs')
            ->where('entry_type', 'expense')
            ->where('entry_id', $expense->id)
            ->first();
        $this->assertSame('system', $audit->actor);
        $this->assertSame('expense.created', $audit->action);
    }

    public function test_new_confirmation_supersedes_waiting_expense_as_menunggu_konfirmasi(): void
    {
        $this->client('Bu X');
        $firstRaw = '[12/24, 10:00] Teknisi: service motor 1,5jt';
        $secondRaw = '[12/24, 10:05] Teknisi: beli keyboard buat Bu X';

        $this->bindAi([
            $firstRaw => $this->expenseEntry([
                'nominal' => ['teks' => '1,5jt', 'bubble_index' => 0],
                'kategori' => 'lain-lain',
                'nama_barang' => 'service motor',
            ]),
            $secondRaw => $this->expenseEntry([
                'klien' => ['placeholder' => 'KLIEN-DIKENAL-1', 'nama_mentah' => null],
                'nominal' => ['teks' => null, 'bubble_index' => null],
                'kategori' => 'sparepart',
                'nama_barang' => 'keyboard',
            ]),
        ]);

        $first = $this->incoming(['raw_text' => $firstRaw]);
        $this->process($first);

        $firstConfirmation = DB::table('pending_confirmations')->sole();

        Carbon::setTestNow(CarbonImmutable::parse('2026-12-24 10:05:00', 'Asia/Jakarta'));
        $second = $this->incoming(['raw_text' => $secondRaw]);
        $this->process($second);

        $firstRow = DB::table('pending_confirmations')->where('id', $firstConfirmation->id)->first();
        $this->assertSame('dipindahkan', $firstRow->state);

        $secondRow = DB::table('pending_confirmations')
            ->where('state', 'menunggu')
            ->sole();
        $this->assertNotSame($firstConfirmation->id, $secondRow->id);

        $expense = Expense::query()->sole();
        $this->assertSame(ExpenseStatus::MenungguKonfirmasi, $expense->status);
        $this->assertNull($expense->paid_on);
        $this->assertSame(1_500_000, $expense->amount);
        $this->assertSame((int) $firstConfirmation->parse_result_id, $expense->parse_result_id);

        $this->assertSame(
            'system',
            DB::table('entry_versions')->where('entry_type', 'expense')->where('entry_id', $expense->id)->value('source'),
        );
        $this->assertSame(
            ConfirmationService::SUPERSEDED_NOTICE,
            $this->outboundPayload("confirm:{$firstConfirmation->id}:superseded")['text'],
        );
    }

    public function test_small_talk_creates_no_entries_and_replies_not_detected(): void
    {
        $raw = '[12/24, 10:00] Teknisi: halo semua';

        $this->bindAi([
            $raw => $this->entry('tidak_ada'),
        ]);

        $message = $this->incoming(['raw_text' => $raw]);
        $this->process($message);

        $this->assertDatabaseCount('expenses', 0);
        $this->assertDatabaseCount('schedules', 0);
        $this->assertDatabaseCount('pending_confirmations', 0);

        $reply = $this->outboundPayload("entry:{$message->update_id}:reply");
        $this->assertSame('tidak ada jadwal atau pengeluaran yang terdeteksi', $reply['text']);
        $this->assertArrayNotHasKey('buttons', $reply);
        $this->assertSame(
            'teks',
            DB::table('outbound_messages')->where('idempotency_key', "entry:{$message->update_id}:reply")->value('kind'),
        );
    }

    public function test_schedule_only_conversation_never_creates_expense(): void
    {
        $this->client('Bu X');
        $raw = '[12/24, 10:00] Teknisi: Bu X minta servis laptop besok jam 10';

        $this->bindAi([
            $raw => $this->entry('jadwal', [
                'klien' => ['placeholder' => 'KLIEN-DIKENAL-1', 'nama_mentah' => null],
                'tanggal' => ['teks' => 'besok', 'bubble_index' => 0],
                'waktu' => ['teks' => 'jam 10', 'bubble_index' => 0],
                'masalah' => 'servis laptop',
                'pekerjaan' => 'laptop_komputer',
            ]),
        ]);

        $message = $this->incoming(['raw_text' => $raw]);
        $this->process($message);

        $schedule = Schedule::query()->sole();
        $this->assertSame('terjadwal', $schedule->status->value);
        $this->assertSame('2026-12-25 03:00:00', $schedule->starts_at->setTimezone('UTC')->format('Y-m-d H:i:s'));
        $this->assertDatabaseCount('expenses', 0);

        $reply = $this->outboundPayload("entry:{$message->update_id}:reply");
        $this->assertStringContainsString('Jadwal tersimpan', $reply['text']);
        $this->assertStringContainsString($schedule->code, $reply['text']);
        $this->assertStringNotContainsString('Rp ', $reply['text']);
    }

    private function process(IncomingMessage $message): void
    {
        $this->assertTrue(app(MessageProcessor::class)->process($message->id));
    }

    private function runCallback(int $messageId): void
    {
        (new ProcessCallbackQuery($messageId))->handle(
            app(ConfirmationService::class),
            app(Outbox::class),
        );
    }

    /**
     * @param  array<string, array<string, mixed>>  $byRawText
     */
    private function bindAi(array $byRawText): void
    {
        $technicians = ['Teknisi'];
        $clients = DB::table('clients')
            ->whereNull('archived_at')
            ->whereNull('merged_into_id')
            ->get(['id', 'name', 'address']);

        $knownClients = [];
        $addresses = [];

        foreach ($clients as $client) {
            $knownClients[(int) $client->id] = (string) $client->name;

            if (is_string($client->address) && trim($client->address) !== '') {
                $addresses[] = trim($client->address);
            }
        }

        $responses = [];
        $headers = app(ConversationHeaderParser::class);
        $masker = app(Masker::class);

        foreach ($byRawText as $raw => $entry) {
            $conversation = $headers->parse(
                $raw,
                new HeaderContext(CarbonImmutable::now('UTC'), $technicians),
            );
            $masked = $masker->maskForAi(
                $conversation,
                new MaskContext($knownClients, array_values(array_unique($addresses)), $technicians),
            );
            $responses[FakeAiParser::keyFor($masked)] = ['entries' => [$entry]];
        }

        $this->app->instance(
            AiParser::class,
            new FakeAiParser(app(ParseResultSchema::class), $responses),
        );
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function expenseEntry(array $overrides = []): array
    {
        return $this->entry('pengeluaran', $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function entry(string $jenis, array $overrides = []): array
    {
        $schema = app(ParseResultSchema::class);
        $entry = $schema->emptyEntry($jenis);
        $entry['keyakinan'] = [
            'jenis' => 0.95,
            'klien' => 0.9,
            'tanggal' => 0.8,
            'waktu' => 0.0,
            'nominal' => 0.95,
            'kategori' => 0.9,
            'keseluruhan' => 0.9,
        ];

        return array_replace_recursive($entry, $overrides);
    }

    private function client(string $name): Client
    {
        return Client::query()->create([
            'type' => 'perorangan',
            'name' => $name,
            'address' => 'Jl. Melati No. 7',
            'default_due_days' => 7,
            'merged_into_id' => null,
            'archived_at' => null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function incoming(array $overrides = []): IncomingMessage
    {
        static $sequence = 1;
        $updateId = $overrides['update_id'] ?? (910000 + $sequence);
        $sequence++;

        $data = array_merge([
            'update_id' => $updateId,
            'update_type' => 'message',
            'update_kind' => 'text',
            'telegram_id' => 1001,
            'chat_id' => 1001,
            'message_id' => 10,
            'reply_to_message_id' => null,
            'callback_data' => null,
            'callback_query_id' => null,
            'raw_text' => 'Halo',
            'content_hash' => null,
            'status' => 'menunggu',
            'attempts' => 0,
            'available_at' => now('UTC')->subMinute(),
            'received_at' => now('UTC'),
        ], $overrides);

        $id = DB::table('pesan_masuk')->insertGetId($data);

        return IncomingMessage::query()->findOrFail($id);
    }

    private function answerText(int $messageId): ?string
    {
        $row = DB::table('outbound_messages')->where('idempotency_key', "answer:cb:{$messageId}")->first();

        if ($row === null) {
            return null;
        }

        $payload = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR);

        return $payload['text'] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    private function outboundPayload(string $key): array
    {
        $row = DB::table('outbound_messages')->where('idempotency_key', $key)->first();
        $this->assertNotNull($row, "Outbound {$key} tidak ditemukan.");

        return json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR);
    }
}
