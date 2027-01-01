<?php

namespace Tests\Feature\Units;

use App\Enums\UnitNoteChannel;
use App\Enums\UnitStatus;
use App\Models\Client;
use App\Models\IncomingMessage;
use App\Models\TelegramUser;
use App\Models\Unit;
use App\Models\UnitNote;
use App\Models\UnitStatusLog;
use App\Services\Telegram\MessageProcessor;
use App\Services\Telegram\Pipeline\MessagePipeline;
use App\Services\Telegram\UpdateIntake;
use App\Services\Units\UnitService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class UnitBotTest extends TestCase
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

    public function test_bot_menampilkan_ringkasan_mengubah_status_dan_mencatat_persetujuan(): void
    {
        Carbon::setTestNow(CarbonImmutable::parse('2026-12-30 02:00:00', 'UTC'));
        $this->telegramUser(1001, 'Admin Bot');
        $unit = $this->makeUnit();
        $pipelineCalls = 0;
        $this->bindPipeline(function () use (&$pipelineCalls): void {
            $pipelineCalls++;
        });

        $summary = $this->send('unit '.$unit->code);
        $summaryText = $this->replyText($summary);
        $this->assertStringContainsString('Unit '.$unit->code, $summaryText);
        $this->assertStringContainsString('Diterima', $summaryText);
        $this->assertStringContainsString('Checklist kurang: -', $summaryText);
        $this->assertStringContainsString('Checklist lebih: -', $summaryText);
        $this->assertStringContainsString('Persetujuan terakhir: belum ada', $summaryText);

        $this->assertStringContainsString('Diagnosa', $this->replyText($this->send('unit '.$unit->code.' diagnosa')));
        $this->assertStringContainsString(
            'Menunggu persetujuan',
            $this->replyText($this->send('unit '.$unit->code.' persetujuan')),
        );
        $this->assertStringContainsString(
            'Dikerjakan',
            $this->replyText($this->send('unit '.$unit->code.' dikerjakan')),
        );
        $approvalReply = $this->replyText($this->send('unit '.$unit->code.' disetujui 350000 via whatsapp'));
        $this->assertStringContainsString('Rp 350.000', $approvalReply);
        $this->assertStringContainsString('whatsapp', $approvalReply);

        $fresh = Unit::query()->findOrFail($unit->id);
        $this->assertSame(UnitStatus::Dikerjakan, $fresh->status);
        $this->assertSame(4, $fresh->version);

        $approval = UnitStatusLog::query()
            ->where('unit_id', $unit->id)
            ->whereNotNull('approved_amount')
            ->orderByDesc('id')
            ->firstOrFail();
        $this->assertSame(350000, $approval->approved_amount);
        $this->assertSame(UnitNoteChannel::Whatsapp, $approval->channel);
        $this->assertSame('Admin Bot', $approval->actor);
        $this->assertSame(UnitStatus::Dikerjakan, $approval->status);

        $this->assertDatabaseHas('audit_logs', [
            'entry_type' => 'unit',
            'entry_id' => $unit->id,
            'action' => 'unit_status_changed',
            'actor' => 'Admin Bot',
        ]);
        $this->assertDatabaseHas('entry_versions', [
            'entry_type' => 'unit',
            'entry_id' => $unit->id,
            'source' => 'bot',
        ]);

        $afterApproval = $this->replyText($this->send('unit '.$unit->code));
        $this->assertStringContainsString('Persetujuan terakhir: Rp 350.000 via whatsapp', $afterApproval);

        $this->assertSame(0, $pipelineCalls);
        $this->assertSame('selesai', IncomingMessage::query()->findOrFail($summary->id)->status->value);

        $repeat = app(MessageProcessor::class)->process($summary->id);
        $this->assertFalse($repeat);
        $this->assertSame(1, DB::table('outbound_messages')
            ->where('idempotency_key', "unit:{$summary->update_id}:reply")
            ->count());
        $this->assertSame(4, Unit::query()->findOrFail($unit->id)->version);
    }

    public function test_bot_menerima_perintah_dikerjakan_lalu_persetujuan_sesuai_kriteria_penerimaan(): void
    {
        Carbon::setTestNow(CarbonImmutable::parse('2026-12-30 02:00:00', 'UTC'));
        $this->telegramUser(1001, 'Teknisi Bot');
        $unit = $this->makeUnit();

        $transition = $this->replyText($this->send('unit '.$unit->code.' dikerjakan'));
        $this->assertStringContainsString('Dikerjakan', $transition);

        $approval = $this->replyText($this->send('unit '.$unit->code.' disetujui 350000 via whatsapp'));
        $this->assertStringContainsString('Rp 350.000', $approval);
        $this->assertStringContainsString('whatsapp', $approval);

        $fresh = Unit::query()->findOrFail($unit->id);
        $this->assertSame(UnitStatus::Dikerjakan, $fresh->status);

        $log = UnitStatusLog::query()
            ->where('unit_id', $unit->id)
            ->whereNotNull('approved_amount')
            ->firstOrFail();
        $this->assertSame(350000, $log->approved_amount);
        $this->assertSame(UnitNoteChannel::Whatsapp, $log->channel);
        $this->assertSame('Teknisi Bot', $log->actor);
    }

    public function test_intake_memproses_update_unit_sekali_dan_mengabaikan_pengirim_tak_terdaftar(): void
    {
        $this->telegramUser(1001, 'Admin Bot');
        $unit = $this->makeUnit();
        $intake = app(UpdateIntake::class);

        $update = [
            'update_id' => 997001,
            'message' => [
                'message_id' => 1,
                'from' => ['id' => 1001],
                'chat' => ['id' => 1001],
                'text' => 'unit '.$unit->code.' diagnosa',
            ],
        ];

        $first = $intake->handle($update);
        $second = $intake->handle($update);

        $this->assertNotNull($first);
        $this->assertNull($second);
        $this->assertSame(1, DB::table('pesan_masuk')->where('update_id', 997001)->count());

        $unregistered = $intake->handle([
            'update_id' => 997002,
            'message' => [
                'message_id' => 2,
                'from' => ['id' => 2002],
                'chat' => ['id' => 2002],
                'text' => 'unit '.$unit->code.' diagnosa',
            ],
        ]);

        $this->assertNull($unregistered);
        $this->assertSame(0, DB::table('pesan_masuk')->where('update_id', 997002)->count());
        $this->assertSame(0, DB::table('outbound_messages')->count());
        $this->assertSame(UnitStatus::Diterima, Unit::query()->findOrFail($unit->id)->status);
    }

    public function test_bot_menambah_kurang_lebih_catatan_dan_menolak_format_serta_duplikat(): void
    {
        Carbon::setTestNow(CarbonImmutable::parse('2026-12-30 02:00:00', 'UTC'));
        $this->telegramUser(1001, 'Admin Bot');
        $unit = $this->makeUnit();

        $kurang = $this->replyText($this->send('unit '.$unit->code.' kurang charger'));
        $this->assertStringContainsString('Barang kurang unit '.$unit->code.' ditambahkan: charger', $kurang);
        $fresh = Unit::query()->findOrFail($unit->id);
        $this->assertSame(['charger'], $fresh->checklist['kurang']);
        $this->assertSame(2, $fresh->version);

        $lebih = $this->replyText($this->send('unit '.$unit->code.' lebih Tas'));
        $this->assertStringContainsString('Barang lebih unit '.$unit->code.' ditambahkan: Tas', $lebih);
        $fresh = Unit::query()->findOrFail($unit->id);
        $this->assertSame(['Tas'], $fresh->checklist['lebih']);
        $this->assertSame(3, $fresh->version);

        $duplicate = $this->replyText($this->send('unit '.$unit->code.' lebih charger'));
        $this->assertStringContainsString('tidak boleh tercatat', $duplicate);
        $fresh = Unit::query()->findOrFail($unit->id);
        $this->assertSame(['Tas'], $fresh->checklist['lebih']);
        $this->assertSame(3, $fresh->version);

        $this->assertStringContainsString(
            'Catatan internal unit '.$unit->code.' ditambahkan',
            $this->replyText($this->send('unit '.$unit->code.' catatan layar retak')),
        );
        $note = UnitNote::query()->where('unit_id', $unit->id)->firstOrFail();
        $this->assertSame('layar retak', $note->body);
        $this->assertFalse($note->client_visible);
        $this->assertSame('Admin Bot', $note->author);

        $this->assertStringContainsString('tidak ditemukan', $this->replyText($this->send('unit U-999')));
        $this->assertStringContainsString('Format perintah unit', $this->replyText($this->send('unit')));
        $this->assertStringContainsString(
            'Format persetujuan salah',
            $this->replyText($this->send('unit '.$unit->code.' disetujui 350000')),
        );
        $this->assertStringContainsString(
            'Saluran persetujuan tidak dikenal',
            $this->replyText($this->send('unit '.$unit->code.' disetujui 350000 via faksimili')),
        );
        $this->assertStringContainsString(
            'Nominal persetujuan harus berupa angka',
            $this->replyText($this->send('unit '.$unit->code.' disetujui abc via whatsapp')),
        );

        $approval = $this->replyText($this->send('unit '.$unit->code.' disetujui 350.000 via tatap muka'));
        $this->assertStringContainsString('Rp 350.000 via tatap_muka', $approval);
        $log = UnitStatusLog::query()
            ->where('unit_id', $unit->id)
            ->whereNotNull('approved_amount')
            ->firstOrFail();
        $this->assertSame(350000, $log->approved_amount);
        $this->assertSame(UnitNoteChannel::TatapMuka, $log->channel);

        $again = $this->replyText($this->send('unit '.$unit->code.' disetujui 350000 via whatsapp'));
        $this->assertStringContainsString('sudah dicatat dalam 5 menit', $again);
        $this->assertSame(1, UnitStatusLog::query()
            ->where('unit_id', $unit->id)
            ->whereNotNull('approved_amount')
            ->count());

        $this->assertDatabaseHas('audit_logs', [
            'entry_type' => 'unit',
            'entry_id' => $unit->id,
            'action' => 'unit.updated',
            'actor' => 'Admin Bot',
        ]);
    }

    public function test_bot_mengabaikan_pengirim_tak_terdaftar_tanpa_mengubah_unit(): void
    {
        $unit = $this->makeUnit();
        $pipelineCalls = 0;
        $this->bindPipeline(function () use (&$pipelineCalls): void {
            $pipelineCalls++;
        });

        $message = $this->send('unit '.$unit->code.' diagnosa', 2002);

        $this->assertSame('selesai', IncomingMessage::query()->findOrFail($message->id)->status->value);
        $this->assertSame(0, DB::table('outbound_messages')->count());
        $this->assertSame(UnitStatus::Diterima, Unit::query()->findOrFail($unit->id)->status);
        $this->assertSame(1, Unit::query()->findOrFail($unit->id)->version);
        $this->assertSame(0, $pipelineCalls);
    }

    private function telegramUser(int $telegramId, string $chatName): TelegramUser
    {
        return TelegramUser::query()->create([
            'telegram_id' => $telegramId,
            'chat_name' => $chatName,
            'started_at' => CarbonImmutable::now('UTC'),
            'revoked_at' => null,
        ]);
    }

    private function makeUnit(): Unit
    {
        $client = Client::query()->create([
            'type' => 'perorangan',
            'name' => 'Bu Contoh',
            'address' => 'Jl. Melati No. 7',
            'default_due_days' => 7,
            'merged_into_id' => null,
            'archived_at' => null,
        ]);

        return app(UnitService::class)->create([
            'client_id' => $client->id,
        ], 'admin@contoh.test', 'admin');
    }

    private function send(string $text, int $telegramId = 1001): IncomingMessage
    {
        static $sequence = 1;
        $updateId = 990000 + $sequence;
        $sequence++;
        $now = CarbonImmutable::now('UTC');

        $id = DB::table('pesan_masuk')->insertGetId([
            'update_id' => $updateId,
            'update_type' => 'message',
            'update_kind' => 'text',
            'telegram_id' => $telegramId,
            'chat_id' => $telegramId,
            'message_id' => 10,
            'reply_to_message_id' => null,
            'callback_data' => null,
            'callback_query_id' => null,
            'raw_text' => $text,
            'content_hash' => null,
            'status' => 'menunggu',
            'attempts' => 0,
            'available_at' => $now->format('Y-m-d H:i:sP'),
            'received_at' => $now->format('Y-m-d H:i:sP'),
        ]);

        $message = IncomingMessage::query()->findOrFail($id);
        $this->assertTrue(app(MessageProcessor::class)->process($message->id));

        return $message;
    }

    private function replyText(IncomingMessage $message): string
    {
        $row = DB::table('outbound_messages')
            ->where('idempotency_key', "unit:{$message->update_id}:reply")
            ->first();
        $this->assertNotNull($row, "Balasan unit untuk update {$message->update_id} tidak ditemukan.");

        $payload = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR);

        return (string) ($payload['text'] ?? '');
    }

    private function bindPipeline(callable $callback): void
    {
        $this->app->instance(MessagePipeline::class, new class($callback) implements MessagePipeline
        {
            public function __construct(private readonly mixed $callback) {}

            public function process(IncomingMessage $message): void
            {
                ($this->callback)($message);
            }
        });
    }
}
