<?php

namespace Tests\Acceptance;

use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Payment;
use App\Services\Portal\PortalTokenService;
use App\Services\Telegram\Guards\LongMessageGuard;
use App\Services\Units\UnitService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use PHPUnit\Framework\Attributes\Group;
use Tests\Acceptance\Support\AcceptanceTestCase;

#[Group('acceptance')]
class AccessAcceptanceTest extends AcceptanceTestCase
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

    public function test_webhook_tanpa_secret_atau_secret_salah_ditolak(): void
    {
        $this->freezeWib('2026-12-27 09:00:00');
        $this->configureWebhook();
        $this->bindChannel();
        $this->activeTelegramUser(1001);

        $update = $this->textUpdate(940001, 1001, 'Halo dari webhook');

        $this->postJson('/telegram/webhook', $update)
            ->assertStatus(403)
            ->assertContent('');

        $this->postJson('/telegram/webhook', $update, [
            'X-Telegram-Bot-Api-Secret-Token' => 'secret-yang-salah',
        ])->assertStatus(403)
            ->assertContent('');

        $this->assertDatabaseCount('pesan_masuk', 0);
        $this->assertDatabaseCount('outbound_messages', 0);
    }

    public function test_pengirim_tak_terdaftar_diabaikan_dan_dicatat_ringkas(): void
    {
        $this->freezeWib('2026-12-27 09:00:00');
        $this->configureWebhook();
        $this->bindChannel();
        $this->activeTelegramUser(1001);

        $secretText = 'Isi rahasia dari akun asing';
        $this->postJson('/telegram/webhook', $this->textUpdate(940002, 9999, $secretText), [
            'X-Telegram-Bot-Api-Secret-Token' => self::SECRET,
        ])->assertOk()->assertExactJson(['ok' => true]);

        $this->assertDatabaseCount('pesan_masuk', 0);
        $this->assertDatabaseCount('outbound_messages', 0);
        $this->assertDatabaseCount('unregistered_sender_logs', 1);

        $log = (array) DB::table('unregistered_sender_logs')->first();
        $this->assertSame(9999, (int) $log['telegram_id']);
        $this->assertArrayNotHasKey('raw_text', $log);
        $this->assertArrayNotHasKey('content_hash', $log);
        $this->assertArrayNotHasKey('callback_data', $log);
        $this->assertStringNotContainsString($secretText, json_encode($log, JSON_THROW_ON_ERROR));
    }

    public function test_pesan_panjang_wajib_konfirmasi_sebelum_disimpan(): void
    {
        $this->freezeWib('2026-12-27 09:00:00');
        $this->bindChannel();
        $this->activeTelegramUser(1001);

        $longRaw = '[27/12, 09:00] Teknisi: besok jam 10 servis laptop Bu Contoh '.str_repeat('x', 4000);
        $this->assertGreaterThan(3900, strlen($longRaw));
        $this->bindAi([$longRaw => $this->scheduleEntry([
            'klien' => ['placeholder' => null, 'nama_mentah' => 'Bu Contoh'],
            'tanggal' => ['teks' => 'besok', 'bubble_index' => 0],
            'waktu' => ['teks' => 'jam 10', 'bubble_index' => 0],
        ])]);

        $message = $this->incoming([
            'update_id' => 940003,
            'message_id' => 811,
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

        $this->runCallback("c:{$pending->id}:ya", 812, 1001);

        $this->assertSame(
            'dijawab',
            DB::table('pending_confirmations')->where('id', $pending->id)->value('state'),
        );
        $this->assertDatabaseCount('schedules', 1);
    }

    public function test_akun_google_tak_terdaftar_ditolak_dan_semua_route_admin_tertutup(): void
    {
        $this->freezeWib('2026-12-27 09:00:00');

        Socialite::fake('google', SocialiteUser::fake([
            'email' => 'orang.asing@contoh.test',
            'email_verified' => true,
        ]));

        $this->get('/auth/google/callback')->assertStatus(403);
        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);

        $this->assertDatabaseCount('clients', 6);

        $this->fixtureParams = $this->prepareFixtures();
        Auth::logout();
        $this->flushSession();
        $this->assertGuest();

        foreach ($this->adminRouteRequests() as [$method, $uri]) {
            $response = $this->call($method, $uri);
            $response->assertStatus(302);
            $this->assertStringContainsString('/login', (string) $response->headers->get('Location'));
        }
    }

    public function test_pengguna_terdaftar_non_admin_ditolak_403_di_semua_route_admin(): void
    {
        $this->fixtureParams = $this->prepareFixtures();
        $nonAdmin = $this->admin('developer@contoh.test', 'developer');

        foreach ($this->adminRouteRequests() as [$method, $uri]) {
            $this->actingAs($nonAdmin)->call($method, $uri)->assertStatus(403);
        }
    }

    /**
     * @return array<string, int|string>
     */
    private function prepareFixtures(): array
    {
        $this->freezeWib('2026-12-27 10:00:00');
        $admin = $this->admin();
        $this->bindChannel();
        $this->activeTelegramUser(1001);
        [$client, $contact] = $this->clientWithContact('Bu Contoh');

        $scheduleRaw = '[27/12, 09:00] Teknisi: besok jam 10 servis laptop Bu Contoh';
        [$schedule] = $this->createScheduleViaMessage($scheduleRaw, $this->scheduleEntry([
            'klien' => ['placeholder' => null, 'nama_mentah' => 'Bu Contoh'],
            'tanggal' => ['teks' => 'besok', 'bubble_index' => 0],
            'waktu' => ['teks' => 'jam 10', 'bubble_index' => 0],
        ]), 101);

        $unit = app(UnitService::class)->create([
            'client_id' => $client->id,
            'schedule_id' => $schedule->id,
        ], 'admin@contoh.test', 'admin');

        $portalToken = app(PortalTokenService::class)
            ->issueForUnit($unit, 'admin@contoh.test')['token'];

        $category = ExpenseCategory::query()->where('name', 'sparepart')->firstOrFail();
        $this->actingAs($admin)->post('/pengeluaran', [
            'amount' => 250000,
            'category_id' => $category->id,
            'spent_on' => '2026-12-27',
            'item_name' => 'RAM uji',
            'status' => 'sudah_dibayar',
            'paid_on' => '2026-12-27',
        ])->assertRedirect();
        $expense = Expense::query()->latest('id')->firstOrFail();

        $this->bindRenderer();
        $invoice = $this->createInvoiceDraft($admin, $client, $contact);
        $this->finalizeInvoice($invoice, $admin);
        $this->postPayment($admin, $invoice, ['amount' => '200000'])->assertRedirect();
        $payment = Payment::query()->latest('id')->firstOrFail();

        $aliasId = (int) DB::table('contact_aliases')->insertGetId([
            'contact_id' => $contact->id,
            'alias' => 'Budi Uji',
        ]);
        $conflictId = (int) DB::table('conflict_cases')->insertGetId([
            'kind' => 'K1',
            'entry_type' => 'schedule',
            'entry_id' => $schedule->id,
            'proposed' => json_encode([], JSON_THROW_ON_ERROR),
            'created_at' => now('UTC'),
        ]);

        return [
            'client' => (int) $client->id,
            'contact' => (int) $contact->id,
            'schedule' => (int) $schedule->id,
            'unit' => (int) $unit->id,
            'expense' => (int) $expense->id,
            'document' => (int) $invoice->id,
            'payment' => (int) $payment->id,
            'category' => (int) $category->id,
            'alias' => $aliasId,
            'conflictCase' => $conflictId,
            'asset' => 'logo',
            'export' => 'contoh-ekspor.tar.age',
            'messageId' => 1,
            'type' => 'schedule',
            'id' => (int) $schedule->id,
            'entryType' => 'schedule',
            'entryId' => (int) $schedule->id,
            'version' => 1,
            'accessToken' => (int) $portalToken->id,
        ];
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    private function adminRouteRequests(): array
    {
        $params = $this->fixtureParams;
        $requests = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $middleware = $route->gatherMiddleware();

            if (! in_array('admin', $middleware, true)) {
                continue;
            }

            $uri = preg_replace_callback(
                '/\{([^}?]+)(\?)?\}/',
                static function (array $matches) use ($params): string {
                    $name = $matches[1];

                    if (! array_key_exists($name, $params)) {
                        throw new \RuntimeException("Parameter route {$name} belum disiapkan.");
                    }

                    return rawurlencode((string) $params[$name]);
                },
                $route->uri(),
            );

            foreach ($route->methods() as $method) {
                if ($method === 'HEAD') {
                    continue;
                }

                $requests[] = [$method, '/'.ltrim((string) $uri, '/')];
            }
        }

        return $requests;
    }

    /** @var array<string, int|string> */
    private array $fixtureParams = [];
}
