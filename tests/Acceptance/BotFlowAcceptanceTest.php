<?php

namespace Tests\Acceptance;

use App\Models\Expense;
use App\Models\IncomingMessage;
use App\Models\Schedule;
use App\Services\Telegram\Guards\LongMessageGuard;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Acceptance\Support\AcceptanceTestCase;

#[Group('acceptance')]
class BotFlowAcceptanceTest extends AcceptanceTestCase
{
    private const SECRET = 'secret-webhook-uji-bukan-rahasia';

    protected function configureWebhook(): void
    {
        config([
            'services.telegram.webhook_secret' => self::SECRET,
            'services.telegram.webhook_secret_previous' => null,
            'telegram.mode' => 'webhook',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function buContohScheduleEntry(): array
    {
        return $this->scheduleEntry([
            'klien' => ['placeholder' => null, 'nama_mentah' => 'Bu Contoh'],
            'tanggal' => ['teks' => 'besok', 'bubble_index' => 0],
            'waktu' => ['teks' => 'jam 10', 'bubble_index' => 0],
        ]);
    }

    public function test_duplicate_update_sequentially_stores_one_message_and_one_schedule(): void
    {
        $this->freezeWib('2026-12-22 09:00:00');
        $this->configureWebhook();
        $this->bindChannel();
        $this->activeTelegramUser(1001);

        $raw = '[22/12, 09:00] Teknisi: besok jam 10 servis laptop Bu Contoh';
        $this->bindAi([$raw => $this->buContohScheduleEntry()]);

        $update = $this->textUpdate(930001, 1001, $raw);
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET];

        $this->postJson('/telegram/webhook', $update, $headers)
            ->assertOk()
            ->assertExactJson(['ok' => true]);
        $this->postJson('/telegram/webhook', $update, $headers)
            ->assertOk()
            ->assertExactJson(['ok' => true]);

        $this->assertDatabaseCount('pesan_masuk', 1);
        $this->assertDatabaseCount('parse_results', 1);
        $this->assertDatabaseCount('schedules', 1);
    }

    public function test_concurrent_duplicate_update_stores_one_message_and_creates_one_schedule(): void
    {
        $this->freezeWib('2026-12-22 09:00:00');
        $this->bindChannel();
        $this->activeTelegramUser(1001);

        $raw = '[22/12, 09:00] Teknisi: besok jam 10 servis laptop Bu Contoh';
        $this->bindAi([$raw => $this->buContohScheduleEntry()]);

        $update = $this->textUpdate(930101, 1001, $raw);
        $env = array_merge($this->childEnv(), ['QUEUE_CONNECTION' => 'deferred']);
        $startAt = microtime(true) + 0.5;
        $processes = [];

        foreach ([1, 2] as $_) {
            $payload = json_encode([
                'env' => $env,
                'start_at' => $startAt,
                'test_now' => Carbon::getTestNow()?->toIso8601String(),
                'update' => $update,
            ], JSON_THROW_ON_ERROR);

            $pipes = [];
            $process = proc_open(
                [PHP_BINARY, base_path('tests/Support/intake-child.php'), $payload],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                base_path(),
                null,
                ['bypass_shell' => true],
            );

            $this->assertIsResource($process);
            fclose($pipes[0]);
            $processes[] = [$process, $pipes];
        }

        $results = [];

        foreach ($processes as [$process, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($process);
            $this->assertSame(0, $exitCode, "Child gagal: {$stderr}");
            $results[] = trim((string) $stdout);
        }

        $inserted = array_values(array_filter($results, static fn (string $result): bool => str_starts_with($result, 'INSERTED:')));
        $skipped = array_values(array_filter($results, static fn (string $result): bool => $result === 'SKIP'));

        $this->assertCount(1, $inserted, 'Hasil child: '.implode(', ', $results));
        $this->assertCount(1, $skipped, 'Hasil child: '.implode(', ', $results));
        $this->assertSame(1, DB::table('pesan_masuk')->where('update_id', 930101)->count());

        $message = IncomingMessage::query()->where('update_id', 930101)->firstOrFail();
        $this->process($message);

        $this->assertDatabaseCount('schedules', 1);
    }

    public function test_duplicate_paste_k7_replies_already_recorded_with_schedule_code(): void
    {
        $this->freezeWib('2026-12-22 09:00:00');
        $this->bindChannel();
        $this->activeTelegramUser(1001);

        $raw = '[22/12, 09:00] Teknisi: besok jam 10 servis laptop Bu Contoh';
        $this->bindAi([$raw => $this->buContohScheduleEntry()]);

        $first = $this->incoming([
            'update_id' => 931001,
            'message_id' => 701,
            'raw_text' => $raw,
            'content_hash' => $this->hashFor($raw),
        ]);
        $this->process($first);

        $schedule = Schedule::query()->firstOrFail();
        $this->assertSame(1, Schedule::query()->count());

        $second = $this->incoming([
            'update_id' => 931002,
            'message_id' => 702,
            'raw_text' => $raw,
            'content_hash' => $this->hashFor($raw),
        ]);
        $this->process($second);

        $this->assertSame(1, Schedule::query()->count());
        $this->assertSame(1, DB::table('conflict_cases')->where('kind', 'K7')->count());

        $outbound = DB::table('outbound_messages')->orderByDesc('id')->first();
        $this->assertNotNull($outbound);
        $payload = json_decode((string) $outbound->payload, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame("Sudah tercatat sebagai {$schedule->code}", $payload['text'] ?? null);
    }

    public function test_webhook_rejects_missing_secret_and_ignores_unregistered_sender(): void
    {
        $this->freezeWib('2026-12-22 09:00:00');
        $this->configureWebhook();
        $this->bindChannel();
        $this->activeTelegramUser(1001);

        $this->postJson('/telegram/webhook', $this->textUpdate(932001, 1001, 'Halo'))
            ->assertStatus(403)
            ->assertContent('');
        $this->assertDatabaseCount('pesan_masuk', 0);

        $secretText = 'Isi rahasia dari akun asing';
        $this->postJson('/telegram/webhook', $this->textUpdate(932002, 9999, $secretText), [
            'X-Telegram-Bot-Api-Secret-Token' => self::SECRET,
        ])->assertOk()->assertExactJson(['ok' => true]);

        $this->assertDatabaseCount('pesan_masuk', 0);
        $this->assertDatabaseCount('unregistered_sender_logs', 1);

        $log = (array) DB::table('unregistered_sender_logs')->first();
        $this->assertSame(9999, (int) $log['telegram_id']);
        $this->assertArrayNotHasKey('raw_text', $log);
        $this->assertArrayNotHasKey('content_hash', $log);
        $this->assertArrayNotHasKey('callback_data', $log);
        $this->assertStringNotContainsString($secretText, json_encode($log, JSON_THROW_ON_ERROR));
    }

    public function test_long_message_warns_and_waits_for_confirmation_before_saving(): void
    {
        $this->freezeWib('2026-12-22 09:00:00');
        $this->bindChannel();
        $this->activeTelegramUser(1001);

        $longRaw = '[22/12, 09:00] Teknisi: besok jam 10 servis laptop Bu Contoh '.str_repeat('x', 4000);
        $this->assertGreaterThan(3900, strlen($longRaw));
        $this->bindAi([$longRaw => $this->buContohScheduleEntry()]);

        $message = $this->incoming([
            'update_id' => 933001,
            'message_id' => 801,
            'raw_text' => $longRaw,
            'content_hash' => $this->hashFor($longRaw),
        ]);
        $this->process($message);

        $this->assertDatabaseCount('schedules', 0);
        $this->assertDatabaseCount('pending_confirmations', 1);

        $pending = DB::table('pending_confirmations')->first();
        $this->assertNotNull($pending);
        $this->assertSame('menunggu', $pending->state);

        $question = DB::table('outbound_messages')->where('kind', 'tombol')->orderByDesc('id')->first();
        $this->assertNotNull($question);
        $payload = json_decode((string) $question->payload, true, 512, JSON_THROW_ON_ERROR);
        $this->assertStringContainsString(LongMessageGuard::WARNING, (string) ($payload['text'] ?? ''));

        $buttons = collect($payload['buttons'] ?? [])->flatten(1);
        $this->assertTrue($buttons->contains(
            static fn (array $button): bool => ($button['callback_data'] ?? null) === "c:{$pending->id}:ya",
        ));

        $this->runCallback("c:{$pending->id}:ya", 802, 1001);

        $this->assertSame(
            'dijawab',
            DB::table('pending_confirmations')->where('id', $pending->id)->value('state'),
        );
        $this->assertDatabaseCount('schedules', 1);
    }

    public function test_unanswered_confirmation_expires_to_menunggu_konfirmasi_and_is_excluded_from_cash_and_receivables(): void
    {
        $this->freezeWib('2026-12-22 09:00:00');
        $this->bindChannel();
        $this->activeTelegramUser(1001);

        $raw = '[22/12, 09:00] Teknisi: beli ram 1,5jt buat Bu Contoh';
        $this->bindAi([$raw => $this->expenseEntry([
            'klien' => ['placeholder' => null, 'nama_mentah' => 'Bu Contoh'],
            'nominal' => ['teks' => '1,5jt', 'bubble_index' => 0],
            'kategori' => 'sparepart',
            'nama_barang' => 'ram',
        ])]);

        $message = $this->incoming([
            'update_id' => 934001,
            'message_id' => 901,
            'raw_text' => $raw,
            'content_hash' => $this->hashFor($raw),
        ]);
        $this->process($message);

        $this->assertDatabaseCount('expenses', 0);
        $this->assertDatabaseCount('pending_confirmations', 1);

        $pending = DB::table('pending_confirmations')->first();
        $this->assertNotNull($pending);
        $this->assertSame('menunggu', $pending->state);

        $this->freezeWib('2026-12-22 21:00:01');
        $this->artisan('confirm:expire')->assertSuccessful();

        $this->assertSame(
            'kedaluwarsa',
            DB::table('pending_confirmations')->where('id', $pending->id)->value('state'),
        );

        $expense = Expense::query()->firstOrFail();
        $this->assertSame('menunggu_konfirmasi', $expense->status->value);
        $this->assertNull($expense->paid_on);
        $this->assertSame(1_500_000, (int) $expense->amount);

        $admin = $this->admin();

        $this->actingAs($admin)
            ->get('/perlu-ditinjau')
            ->assertOk()
            ->assertInertia(function ($page) use ($expense): void {
                $page->component('Review/Index')
                    ->where('tab', 'menunggu_konfirmasi')
                    ->where('counts.menunggu_konfirmasi', 1)
                    ->where('rows.0.type', 'expense')
                    ->where('rows.0.code', $expense->code)
                    ->where('rows.0.status_label', 'Menunggu konfirmasi');
            });

        $this->actingAs($admin)
            ->get('/rekap-kas?bulan=2026-12')
            ->assertOk()
            ->assertInertia(function ($page): void {
                $page->component('CashReport/Index')
                    ->where('report.income', '0')
                    ->where('report.expense', '0')
                    ->where('report.expense_count', 0)
                    ->where('report.pending.expense_waiting', 1);
            });

        $this->actingAs($admin)
            ->get('/piutang')
            ->assertOk()
            ->assertInertia(function ($page): void {
                $page->component('Receivables/Index')
                    ->where('summary.count', 0)
                    ->where('summary.total', '0')
                    ->where('rows.total', 0);
            });
    }
}
