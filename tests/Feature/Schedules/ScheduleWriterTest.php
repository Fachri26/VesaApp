<?php

namespace Tests\Feature\Schedules;

use App\Models\Client;
use App\Services\Bot\ScheduleReplyFormatter;
use App\Services\Parser\Decision\EntryDraft;
use App\Services\Schedules\ScheduleWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ScheduleWriterTest extends TestCase
{
    use RefreshDatabase;

    public function test_clear_schedule_saves_code_version_history_audit_and_reply_buttons(): void
    {
        $client = $this->client('Bu Contoh', 'Jl. Melati No. 7');
        $parseResultId = $this->parseResult();
        $writer = app(ScheduleWriter::class);

        $schedule = $writer->createFromBot(
            $this->draft($client, [
                'starts_at' => '2026-12-23 08:22:00',
                'problem' => 'Servis laptop',
            ]),
            'terjadwal',
            'bot',
            $parseResultId,
            '1001',
        );

        $this->assertMatchesRegularExpression('/^J-\d+$/', $schedule->code);
        $this->assertSame(1, $schedule->version);
        $this->assertSame('terjadwal', $schedule->status->value);
        $this->assertTrue($schedule->time_exact);
        $this->assertNull($schedule->window_end);
        $this->assertSame('Jl. Melati No. 7', $schedule->location);
        $this->assertSame($parseResultId, $schedule->parse_result_id);
        $this->assertSame('2026-12-23 08:22:00', $schedule->starts_at->setTimezone('UTC')->format('Y-m-d H:i:s'));

        $versions = DB::table('entry_versions')->where('entry_type', 'schedule')->where('entry_id', $schedule->id)->get();
        $this->assertCount(1, $versions);
        $this->assertSame('bot', $versions->first()->source);
        $this->assertSame($parseResultId, (int) $versions->first()->parse_result_id);
        $this->assertSame(1, (int) $versions->first()->version);

        $audits = DB::table('audit_logs')->where('entry_type', 'schedule')->where('entry_id', $schedule->id)->get();
        $this->assertCount(1, $audits);
        $this->assertSame('1001', $audits->first()->actor);
        $this->assertSame('schedule.created', $audits->first()->action);

        $reply = app(ScheduleReplyFormatter::class)->format($schedule->fresh());
        $this->assertStringContainsString('Rabu, 23 Desember 2026', $reply['text']);
        $this->assertStringContainsString('15.22 WIB', $reply['text']);
        $this->assertStringContainsString('Bu Contoh', $reply['text']);
        $this->assertStringContainsString($schedule->code, $reply['text']);
        $this->assertCount(1, $reply['buttons']);
        $this->assertCount(3, $reply['buttons'][0]);

        $callbacks = array_column($reply['buttons'][0], 'callback_data');
        $this->assertSame([
            "j:{$schedule->id}:batal:1",
            "j:{$schedule->id}:ubah:1",
            "j:{$schedule->id}:replay:1",
        ], $callbacks);

        foreach ($callbacks as $callback) {
            $this->assertLessThanOrEqual(64, strlen($callback));
        }
    }

    public function test_tentative_schedule_has_window_and_not_agreed_schedule_has_null_start(): void
    {
        $client = $this->client('Bu Contoh', 'Jl. Melati No. 7');
        $writer = app(ScheduleWriter::class);

        $tentative = $writer->createFromBot(
            $this->draft($client, [
                'starts_at' => '2026-12-23 00:00:00',
                'window_end' => '2026-12-23 04:00:00',
                'time_exact' => false,
                'tentative' => true,
                'status' => 'tentatif',
            ]),
            'tentatif',
            'bot',
            $this->parseResult(),
            '1001',
        );

        $this->assertSame('tentatif', $tentative->status->value);
        $this->assertFalse($tentative->time_exact);
        $this->assertNotNull($tentative->window_end);
        $this->assertSame('2026-12-23 04:00:00', $tentative->window_end->setTimezone('UTC')->format('Y-m-d H:i:s'));

        $reply = app(ScheduleReplyFormatter::class)->format($tentative);
        $this->assertStringContainsString('pagi 07.00–11.00 WIB', $reply['text']);

        $notAgreed = $writer->createFromBot(
            $this->draft($client, [
                'starts_at' => null,
                'window_end' => null,
                'time_exact' => false,
                'tentative' => true,
            ]),
            'belum_sepakat',
            'bot',
            $this->parseResult(),
            '1001',
        );

        $this->assertSame('belum_sepakat', $notAgreed->status->value);
        $this->assertNull($notAgreed->starts_at);
        $this->assertFalse($notAgreed->reminder_enabled);

        $notAgreedReply = app(ScheduleReplyFormatter::class)->format($notAgreed);
        $this->assertStringContainsString('belum sepakat', $notAgreedReply['text']);
        $this->assertStringContainsString('tampil di web', $notAgreedReply['text']);
        $this->assertCount(2, $notAgreedReply['buttons'][0]);
        $this->assertSame([
            "j:{$notAgreed->id}:batal:1",
            "j:{$notAgreed->id}:ubah:1",
        ], array_column($notAgreedReply['buttons'][0], 'callback_data'));
    }

    public function test_same_parse_result_id_creates_only_one_schedule(): void
    {
        $client = $this->client('Bu Contoh', 'Jl. Melati No. 7');
        $parseResultId = $this->parseResult();
        $writer = app(ScheduleWriter::class);
        $draft = $this->draft($client, ['starts_at' => '2026-12-23 08:22:00']);

        $first = $writer->createFromBot($draft, 'terjadwal', 'bot', $parseResultId, '1001');
        $second = $writer->createFromBot($draft, 'terjadwal', 'bot', $parseResultId, '1001');

        $this->assertSame($first->id, $second->id);
        $this->assertDatabaseCount('schedules', 1);
        $this->assertSame(1, DB::table('entry_versions')->where('entry_type', 'schedule')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('entry_type', 'schedule')->count());
    }

    private function draft(Client $client, array $overrides = []): EntryDraft
    {
        return EntryDraft::fromArray(array_replace([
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
        ], $overrides));
    }

    private function client(string $name, string $address): Client
    {
        return Client::query()->create([
            'type' => 'perorangan',
            'name' => $name,
            'address' => $address,
            'default_due_days' => 7,
            'merged_into_id' => null,
            'archived_at' => null,
        ]);
    }

    private function parseResult(): int
    {
        static $sequence = 1;
        $updateId = 700000 + $sequence;
        $messageId = DB::table('pesan_masuk')->insertGetId([
            'update_id' => $updateId,
            'update_type' => 'message',
            'update_kind' => 'text',
            'telegram_id' => 1001,
            'chat_id' => 1001,
            'message_id' => $sequence,
            'status' => 'selesai',
            'attempts' => 0,
            'available_at' => now(),
            'received_at' => now(),
        ]);
        $sequence++;

        return (int) DB::table('parse_results')->insertGetId([
            'message_id' => $messageId,
            'result' => json_encode(['entries' => []], JSON_THROW_ON_ERROR),
            'masked_text' => null,
            'confidence' => 0.9,
            'created_at' => now(),
        ]);
    }
}
