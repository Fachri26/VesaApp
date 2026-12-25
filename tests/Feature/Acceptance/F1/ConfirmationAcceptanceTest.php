<?php

namespace Tests\Feature\Acceptance\F1;

use App\Jobs\ProcessCallbackQuery;
use App\Models\Client;
use App\Services\Messaging\Outbox;
use App\Services\Parser\Decision\Decision;
use App\Services\Parser\Decision\Question;
use App\Services\Telegram\ConfirmationService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('acceptance-f1')]
class ConfirmationAcceptanceTest extends TestCase
{
    use F1AcceptanceHelpers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->seedReferenceData();
    }

    protected function tearDown(): void
    {
        $this->unfreeze();
        parent::tearDown();
    }

    public function test_approved_callback_saves_single_schedule(): void
    {
        $this->freezeAt('2026-12-24 10:00:00');
        $client = $this->client('Bu Contoh');
        $source = $this->incoming(['raw_text' => 'Percakapan Bu Contoh']);
        $parseId = $this->parseResult($source->id);
        $confirmation = app(ConfirmationService::class)->open(
            1001,
            1001,
            $source->id,
            $parseId,
            $this->decision($client),
            500,
        );

        $question = $this->outboundPayload("confirm:{$confirmation->id}:question");
        $this->assertSame("c:{$confirmation->id}:ya", $question['buttons'][0][0]['callback_data']);
        $this->assertSame("c:{$confirmation->id}:batal", $question['buttons'][0][1]['callback_data']);

        $callback = $this->incoming([
            'update_type' => 'callback_query',
            'update_kind' => 'callback_query',
            'message_id' => 500,
            'callback_data' => "c:{$confirmation->id}:ya",
            'callback_query_id' => 'cbq-f1-ya',
            'raw_text' => null,
            'status' => 'menunggu',
        ]);
        $this->runCallback($callback->id);

        $this->assertSame('dijawab', DB::table('pending_confirmations')->where('id', $confirmation->id)->value('state'));
        $this->assertDatabaseCount('schedules', 1);
        $schedule = DB::table('schedules')->first();
        $this->assertSame('terjadwal', $schedule->status);
        $this->assertSame('2026-12-23 08:22:00', CarbonImmutable::parse($schedule->starts_at, 'UTC')->format('Y-m-d H:i:s'));
        $this->assertSame(1, DB::table('entry_versions')->where('entry_type', 'schedule')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('entry_type', 'schedule')->count());

        $duplicate = $this->incoming([
            'update_type' => 'callback_query',
            'update_kind' => 'callback_query',
            'message_id' => 500,
            'callback_data' => "c:{$confirmation->id}:ya",
            'callback_query_id' => 'cbq-f1-ya-2',
            'raw_text' => null,
            'status' => 'menunggu',
        ]);
        $this->runCallback($duplicate->id);

        $this->assertDatabaseCount('schedules', 1);
        $this->assertSame(ConfirmationService::STALE_TEXT, $this->answerText($duplicate->id));
    }

    public function test_unanswered_confirmation_expires_to_waiting_review(): void
    {
        $this->freezeAt('2026-12-24 10:00:00');
        $client = $this->client('Bu Contoh');
        $source = $this->incoming(['raw_text' => 'Percakapan Bu Contoh']);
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

        $this->freezeAt('2026-12-24 21:59:00');
        $this->artisan('confirm:expire')->assertSuccessful();
        $this->assertSame('menunggu', DB::table('pending_confirmations')->where('id', $confirmation->id)->value('state'));
        $this->assertDatabaseCount('schedules', 0);

        $this->freezeAt('2026-12-24 22:01:00');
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

        $version = DB::table('entry_versions')->where('entry_type', 'schedule')->where('entry_id', $schedule->id)->first();
        $this->assertSame('system', $version->source);
        $audit = DB::table('audit_logs')->where('entry_type', 'schedule')->where('entry_id', $schedule->id)->first();
        $this->assertSame('schedule.created', $audit->action);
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
}
