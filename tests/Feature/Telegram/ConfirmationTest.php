<?php

namespace Tests\Feature\Telegram;

use App\Jobs\ProcessCallbackQuery;
use App\Models\Client;
use App\Models\IncomingMessage;
use App\Services\Messaging\Outbox;
use App\Services\Parser\Decision\Decision;
use App\Services\Parser\Decision\Question;
use App\Services\Telegram\ConfirmationCallback;
use App\Services\Telegram\ConfirmationService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Tests\TestCase;

class ConfirmationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_confirmation_opened_at_10_wib_expires_at_2201_and_not_at_2159(): void
    {
        Carbon::setTestNow(CarbonImmutable::parse('2026-12-24 10:00:00', 'Asia/Jakarta'));
        $client = $this->client('Bu Contoh');
        $source = $this->incoming(['raw_text' => 'Percakapan baru']);
        $parseId = $this->parseResult($source->id);
        $confirmation = app(ConfirmationService::class)->open(
            1001,
            1001,
            $source->id,
            $parseId,
            $this->decision($client),
            500,
        );

        $row = DB::table('pending_confirmations')->where('id', $confirmation->id)->first();
        $this->assertSame('menunggu', $row->state);
        $this->assertSame('2026-12-24 15:00:00', CarbonImmutable::parse($row->expires_at)->setTimezone('UTC')->format('Y-m-d H:i:s'));

        $question = $this->outboundPayload("confirm:{$confirmation->id}:question");
        $this->assertStringContainsString(ConfirmationService::NOTICE, $question['text']);
        $this->assertSame("c:{$confirmation->id}:ya", $question['buttons'][0][0]['callback_data']);
        $this->assertSame("c:{$confirmation->id}:batal", $question['buttons'][0][1]['callback_data']);

        Carbon::setTestNow(CarbonImmutable::parse('2026-12-24 21:59:00', 'Asia/Jakarta'));
        $this->artisan('confirm:expire')->assertSuccessful();
        $this->assertSame('menunggu', DB::table('pending_confirmations')->where('id', $confirmation->id)->value('state'));
        $this->assertDatabaseCount('schedules', 0);

        Carbon::setTestNow(CarbonImmutable::parse('2026-12-24 22:01:00', 'Asia/Jakarta'));
        $this->artisan('confirm:expire')->assertSuccessful();

        $expired = DB::table('pending_confirmations')->where('id', $confirmation->id)->first();
        $this->assertSame('kedaluwarsa', $expired->state);
        $this->assertNotNull($expired->closed_at);
        $this->assertDatabaseCount('schedules', 1);

        $schedule = DB::table('schedules')->first();
        $this->assertSame('menunggu_konfirmasi', $schedule->status);
        $this->assertSame($parseId, (int) $schedule->parse_result_id);
        $this->assertFalse((bool) $schedule->reminder_enabled);
        $this->assertSame(1, (int) $schedule->version);
        $this->assertSame('2026-12-23 08:22:00', CarbonImmutable::parse($schedule->starts_at, 'UTC')->format('Y-m-d H:i:s'));

        $version = DB::table('entry_versions')->where('entry_type', 'schedule')->where('entry_id', $schedule->id)->first();
        $this->assertSame('system', $version->source);
        $audit = DB::table('audit_logs')->where('entry_type', 'schedule')->where('entry_id', $schedule->id)->first();
        $this->assertSame('system', $audit->actor);
        $this->assertSame('schedule.created', $audit->action);
    }

    public function test_double_approve_callback_creates_one_entry_one_audit_and_second_gets_stale_answer(): void
    {
        Carbon::setTestNow(CarbonImmutable::parse('2026-12-24 10:00:00', 'Asia/Jakarta'));
        $client = $this->client('Bu Contoh');
        $source = $this->incoming(['raw_text' => 'Percakapan']);
        $parseId = $this->parseResult($source->id);
        $confirmation = app(ConfirmationService::class)->open(
            1001,
            1001,
            $source->id,
            $parseId,
            $this->decision($client),
            500,
        );

        $first = $this->incoming([
            'update_type' => 'callback_query',
            'update_kind' => 'callback_query',
            'message_id' => 500,
            'callback_data' => "c:{$confirmation->id}:ya",
            'callback_query_id' => 'cbq-1',
            'raw_text' => null,
            'status' => 'menunggu',
        ]);
        $this->runCallback($first->id);

        $this->assertSame('dijawab', DB::table('pending_confirmations')->where('id', $confirmation->id)->value('state'));
        $this->assertDatabaseCount('schedules', 1);
        $this->assertSame(1, DB::table('entry_versions')->where('entry_type', 'schedule')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('entry_type', 'schedule')->count());

        $edit = $this->outboundPayload("confirm:{$confirmation->id}:edit");
        $this->assertSame(500, $edit['message_id']);
        $this->assertStringContainsString('Jadwal tersimpan', $edit['text']);
        $this->assertCount(3, $edit['buttons'][0]);
        $this->assertSame('Konfirmasi disimpan.', $this->answerText($first->id));

        $second = $this->incoming([
            'update_type' => 'callback_query',
            'update_kind' => 'callback_query',
            'message_id' => 500,
            'callback_data' => "c:{$confirmation->id}:ya",
            'callback_query_id' => 'cbq-2',
            'raw_text' => null,
            'status' => 'menunggu',
        ]);
        $this->runCallback($second->id);

        $this->assertSame(1, DB::table('schedules')->count());
        $this->assertSame(1, DB::table('entry_versions')->where('entry_type', 'schedule')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('entry_type', 'schedule')->count());
        $this->assertSame(ConfirmationService::STALE_TEXT, $this->answerText($second->id));

        $source2 = $this->incoming(['raw_text' => 'Percakapan kedua']);
        $parseId2 = $this->parseResult($source2->id);
        $confirmation2 = app(ConfirmationService::class)->open(
            1001,
            1001,
            $source2->id,
            $parseId2,
            $this->decision($client),
            600,
        );

        $foreign = $this->incoming([
            'telegram_id' => 2002,
            'chat_id' => 2002,
            'update_type' => 'callback_query',
            'update_kind' => 'callback_query',
            'message_id' => 600,
            'callback_data' => "c:{$confirmation2->id}:ya",
            'callback_query_id' => 'cbq-3',
            'raw_text' => null,
            'status' => 'menunggu',
        ]);
        $this->runCallback($foreign->id);

        $this->assertSame('menunggu', DB::table('pending_confirmations')->where('id', $confirmation2->id)->value('state'));
        $this->assertSame(1, DB::table('schedules')->count());
        $this->assertSame('Tombol ini bukan milik Anda.', $this->answerText($foreign->id));

        $reject = $this->incoming([
            'update_type' => 'callback_query',
            'update_kind' => 'callback_query',
            'message_id' => 600,
            'callback_data' => "c:{$confirmation2->id}:batal",
            'callback_query_id' => 'cbq-4',
            'raw_text' => null,
            'status' => 'menunggu',
        ]);
        $this->runCallback($reject->id);

        $this->assertSame('ditolak', DB::table('pending_confirmations')->where('id', $confirmation2->id)->value('state'));
        $this->assertSame(1, DB::table('schedules')->count());
        $this->assertStringContainsString('dibatalkan', $this->outboundPayload("confirm:{$confirmation2->id}:edit")['text']);
    }

    public function test_new_conversation_supersedes_waiting_confirmation_and_hmm_never_saves(): void
    {
        Carbon::setTestNow(CarbonImmutable::parse('2026-12-24 10:00:00', 'Asia/Jakarta'));
        $client = $this->client('Bu Contoh');
        $service = app(ConfirmationService::class);

        $source1 = $this->incoming(['raw_text' => 'Percakapan pertama']);
        $parse1 = $this->parseResult($source1->id);
        $first = $service->open(1001, 1001, $source1->id, $parse1, $this->decision($client), 500);

        $source2 = $this->incoming(['raw_text' => 'Percakapan kedua']);
        $parse2 = $this->parseResult($source2->id);
        $second = $service->open(1001, 1001, $source2->id, $parse2, $this->decision($client), 600);

        $this->assertSame('dipindahkan', DB::table('pending_confirmations')->where('id', $first->id)->value('state'));
        $this->assertSame('menunggu', DB::table('pending_confirmations')->where('id', $second->id)->value('state'));
        $this->assertDatabaseCount('schedules', 1);

        $schedule = DB::table('schedules')->first();
        $this->assertSame('menunggu_konfirmasi', $schedule->status);
        $this->assertSame($parse1, (int) $schedule->parse_result_id);

        $notice = $this->outboundPayload("confirm:{$first->id}:superseded");
        $this->assertSame(ConfirmationService::SUPERSEDED_NOTICE, $notice['text']);

        $replyToOld = $this->incoming([
            'raw_text' => 'ya',
            'message_id' => 900,
            'reply_to_message_id' => 500,
            'status' => 'selesai',
        ]);
        $this->assertFalse($service->handleTextReply($replyToOld));
        $this->assertSame('menunggu', DB::table('pending_confirmations')->where('id', $second->id)->value('state'));
        $this->assertDatabaseCount('schedules', 1);

        $hmm1 = $this->incoming(['raw_text' => 'hmm', 'message_id' => 901, 'status' => 'selesai']);
        $this->assertFalse($service->handleTextReply($hmm1));
        $this->assertDatabaseCount('schedules', 1);
        $this->assertSame(1, $this->outboundCountByText('Balas ya untuk menyimpan atau batal untuk membatalkan.'));

        $hmm2 = $this->incoming(['raw_text' => 'hmm lagi', 'message_id' => 902, 'status' => 'selesai']);
        $this->assertFalse($service->handleTextReply($hmm2));
        $this->assertSame(1, $this->outboundCountByText('Balas ya untuk menyimpan atau batal untuk membatalkan.'));
        $this->assertDatabaseCount('schedules', 1);

        $yes = $this->incoming(['raw_text' => 'Ya', 'message_id' => 903, 'status' => 'selesai']);
        $this->assertTrue($service->handleTextReply($yes));
        $this->assertSame('dijawab', DB::table('pending_confirmations')->where('id', $second->id)->value('state'));
        $this->assertDatabaseCount('schedules', 2);
        $saved = DB::table('schedules')->where('parse_result_id', $parse2)->first();
        $this->assertNotNull($saved);
        $this->assertSame('terjadwal', $saved->status);
        $this->assertStringContainsString('Jadwal tersimpan', $this->outboundPayload("confirm:{$second->id}:edit")['text']);
    }

    public function test_stale_callback_states_are_rejected_and_jp_namespaces_are_not_confirmations(): void
    {
        $parsed = ConfirmationCallback::parse('c:12:ya:A');
        $this->assertNotNull($parsed);
        $this->assertSame(12, $parsed->confirmationId);
        $this->assertSame('ya', $parsed->action);
        $this->assertSame('A', $parsed->option);
        $this->assertNull(ConfirmationCallback::parse('j:5:batal:1'));
        $this->assertNull(ConfirmationCallback::parse('p:7:batal:1'));

        try {
            ConfirmationCallback::parse('c:x:ya');
            $this->fail('Callback dengan ID tidak valid seharusnya ditolak.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        Carbon::setTestNow(CarbonImmutable::parse('2026-12-24 10:00:00', 'Asia/Jakarta'));
        $client = $this->client('Bu Contoh');
        $service = app(ConfirmationService::class);

        $source = $this->incoming(['raw_text' => 'Percakapan ditolak']);
        $parseId = $this->parseResult($source->id);
        $confirmation = $service->open(1001, 1001, $source->id, $parseId, $this->decision($client), 500);

        $reject = $this->incoming([
            'update_type' => 'callback_query',
            'update_kind' => 'callback_query',
            'message_id' => 500,
            'callback_data' => "c:{$confirmation->id}:batal",
            'callback_query_id' => 'cbq-reject',
            'raw_text' => null,
            'status' => 'menunggu',
        ]);
        $this->runCallback($reject->id);
        $this->assertSame('ditolak', DB::table('pending_confirmations')->where('id', $confirmation->id)->value('state'));

        $afterReject = $this->incoming([
            'update_type' => 'callback_query',
            'update_kind' => 'callback_query',
            'message_id' => 500,
            'callback_data' => "c:{$confirmation->id}:ya",
            'callback_query_id' => 'cbq-after-reject',
            'raw_text' => null,
            'status' => 'menunggu',
        ]);
        $this->runCallback($afterReject->id);
        $this->assertDatabaseCount('schedules', 0);
        $this->assertSame(ConfirmationService::STALE_TEXT, $this->answerText($afterReject->id));

        $source2 = $this->incoming(['raw_text' => 'Percakapan kedaluwarsa']);
        $parseId2 = $this->parseResult($source2->id);
        $expiring = $service->open(1001, 1001, $source2->id, $parseId2, $this->decision($client), 600);

        Carbon::setTestNow(CarbonImmutable::parse('2026-12-24 22:01:00', 'Asia/Jakarta'));
        $this->artisan('confirm:expire')->assertSuccessful();
        $this->assertSame('kedaluwarsa', DB::table('pending_confirmations')->where('id', $expiring->id)->value('state'));
        $this->assertDatabaseCount('schedules', 1);

        $afterExpire = $this->incoming([
            'update_type' => 'callback_query',
            'update_kind' => 'callback_query',
            'message_id' => 600,
            'callback_data' => "c:{$expiring->id}:ya",
            'callback_query_id' => 'cbq-after-expire',
            'raw_text' => null,
            'status' => 'menunggu',
        ]);
        $this->runCallback($afterExpire->id);
        $this->assertSame(1, DB::table('schedules')->count());
        $this->assertSame(ConfirmationService::STALE_TEXT, $this->answerText($afterExpire->id));

        $postSave = $this->incoming([
            'update_type' => 'callback_query',
            'update_kind' => 'callback_query',
            'message_id' => 700,
            'callback_data' => 'j:1:batal:1',
            'callback_query_id' => 'cbq-js',
            'raw_text' => null,
            'status' => 'menunggu',
        ]);
        $this->runCallback($postSave->id);
        $this->assertSame('selesai', DB::table('pesan_masuk')->where('id', $postSave->id)->value('status'));
        $this->assertSame(1, DB::table('schedules')->count());
        $this->assertSame(ConfirmationService::STALE_TEXT, $this->answerText($postSave->id));
        $this->assertSame(3, $this->outboundCountByText(ConfirmationService::STALE_TEXT));
    }

    private function decision(Client $client): Decision
    {
        return new Decision(
            Decision::OUTCOME_TANYA,
            [
                'jenis' => 'jadwal',
                'client_id' => $client->id,
                'contact_id' => null,
                'job_type' => 'laptop_komputer',
                'starts_at' => '2026-12-23 08:22:00',
                'window_end' => null,
                'duration_min' => 60,
                'time_exact' => true,
                'tentative' => false,
                'location' => null,
                'problem' => 'Servis laptop',
                'status' => 'terjadwal',
                'tanggal_lengkap_wib' => 'Rabu, 23 Desember 2026',
            ],
            [
                new Question('tanggal', 'Konfirmasi jadwal Rabu, 23 Desember 2026 pukul 15.22 WIB?', [
                    ['text' => 'Ya, simpan', 'callback_data' => 'c:0:ya'],
                    ['text' => 'Batal', 'callback_data' => 'c:0:batal'],
                ], 2),
            ],
            ['tanpa_header'],
        );
    }

    private function runCallback(int $messageId): void
    {
        (new ProcessCallbackQuery($messageId))->handle(
            app(ConfirmationService::class),
            app(Outbox::class),
        );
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

    private function outboundCountByText(string $text): int
    {
        $count = 0;

        foreach (DB::table('outbound_messages')->get() as $row) {
            $payload = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR);

            if (($payload['text'] ?? null) === $text) {
                $count++;
            }
        }

        return $count;
    }

    private function incoming(array $overrides = []): IncomingMessage
    {
        static $sequence = 1;
        $updateId = $overrides['update_id'] ?? (800000 + $sequence);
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
            'status' => 'selesai',
            'attempts' => 0,
            'available_at' => now(),
            'received_at' => now(),
        ], $overrides);

        $id = DB::table('pesan_masuk')->insertGetId($data);

        return IncomingMessage::query()->findOrFail($id);
    }

    private function parseResult(int $messageId): int
    {
        return (int) DB::table('parse_results')->insertGetId([
            'message_id' => $messageId,
            'result' => json_encode(['entries' => []], JSON_THROW_ON_ERROR),
            'masked_text' => null,
            'confidence' => 0.9,
            'created_at' => now(),
        ]);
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
}
