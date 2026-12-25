<?php

namespace Tests\Feature\Conflicts;

use App\Enums\ConflictKind;
use App\Exceptions\Conflicts\ConflictAlreadyResolvedException;
use App\Models\ConflictCase;
use App\Models\User;
use App\Services\Conflicts\ConflictCaseService;
use App\Services\Conflicts\ConflictHandler;
use App\Services\Conflicts\ConflictRegistry;
use App\Services\Settings\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class ConflictCaseServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_open_menyimpan_kasus_belum_selesai_dengan_opsi_dan_default_dari_pengaturan(): void
    {
        $handler = $this->registerHandler();
        $service = app(ConflictCaseService::class);

        $case = $service->open(
            ConflictKind::K1,
            'schedule',
            42,
            ['old' => ['starts_at' => '2026-12-25 10:00'], 'new' => ['starts_at' => '2026-12-25 11:00']],
            null,
            'bot:123',
        );

        $this->assertSame('K1', $case->kind->value);
        $this->assertNull($case->chosen_option);
        $this->assertNull($case->resolved_by);
        $this->assertNull($case->resolved_at);
        $this->assertDatabaseHas('conflict_cases', [
            'id' => $case->id,
            'kind' => 'K1',
            'entry_type' => 'schedule',
            'entry_id' => 42,
            'chosen_option' => null,
            'resolved_at' => null,
        ]);

        $open = $service->openCases();
        $this->assertCount(1, $open);
        $this->assertSame($case->id, $open->first()->id);
        $this->assertSame($handler->options(), $open->first()->options);
        $this->assertSame('A', $open->first()->default_option);

        Settings::set('conflict.K1', 'C', 'admin@contoh.test');
        $openAgain = $service->openCases();
        $this->assertSame('C', $openAgain->first()->default_option);

        $forEntry = $service->forEntry('schedule', 42);
        $this->assertCount(1, $forEntry);
        $this->assertSame($case->id, $forEntry->first()->id);
        $this->assertCount(0, $service->forEntry('schedule', 99));
    }

    public function test_resolve_memanggil_apply_sekali_dan_menulis_tepat_satu_audit_serta_tidak_berubah_saat_default_diganti(): void
    {
        $handler = $this->registerHandler();
        $service = app(ConflictCaseService::class);
        $admin = $this->admin();
        $case = $service->open(ConflictKind::K1, 'schedule', 7, ['reason' => 'mirip']);

        $resolved = $service->resolve($case->id, 'B', $admin, 'pakai opsi B');

        $this->assertSame(1, $handler->applyCalls);
        $this->assertSame('B', $handler->lastOption);
        $this->assertSame($admin->email, $handler->lastActor);
        $this->assertSame('B', $resolved->chosen_option);
        $this->assertSame($admin->id, $resolved->resolved_by);
        $this->assertNotNull($resolved->resolved_at);

        $this->assertSame(1, DB::table('audit_logs')->where('action', 'conflict_resolved')->count());
        $audit = DB::table('audit_logs')->where('action', 'conflict_resolved')->first();
        $changes = json_decode($audit->changes, true);
        $this->assertSame('K1', $changes['kind']);
        $this->assertSame('B', $changes['chosen_option']);
        $this->assertSame('schedule', $changes['entry']['type']);
        $this->assertSame(7, $changes['entry']['id']);
        $this->assertSame('pakai opsi B', $changes['note']);
        $this->assertSame('schedule', $audit->entry_type);
        $this->assertSame(7, (int) $audit->entry_id);

        Settings::set('conflict.K1', 'C', 'admin@contoh.test');
        $stored = ConflictCase::query()->findOrFail($case->id);
        $this->assertSame('B', $stored->chosen_option);
        $this->assertCount(0, $service->openCases());

        try {
            $service->resolve($case->id, 'A', $admin);
            $this->fail('Resolve kedua seharusnya ditolak.');
        } catch (ConflictAlreadyResolvedException) {
            // diharapkan
        }

        $this->assertSame(1, $handler->applyCalls);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'conflict_resolved')->count());
        $this->assertSame('B', $stored->fresh()->chosen_option);
    }

    public function test_resolve_opsi_tidak_dikenal_ditolak_tanpa_efek(): void
    {
        $handler = $this->registerHandler();
        $service = app(ConflictCaseService::class);
        $admin = $this->admin();
        $case = $service->open(ConflictKind::K1, 'schedule', 8);

        try {
            $service->resolve($case->id, 'Z', $admin);
            $this->fail('Opsi tidak dikenal seharusnya ditolak.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('Opsi tidak dikenal', $exception->getMessage());
        }

        $this->assertSame(0, $handler->applyCalls);
        $this->assertNull($case->fresh()->chosen_option);
        $this->assertNull($case->fresh()->resolved_at);
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'conflict_resolved')->count());
    }

    public function test_resolve_tanpa_handler_ditolak_dengan_opsi_belum_tersedia(): void
    {
        $service = app(ConflictCaseService::class);
        $admin = $this->admin();
        $case = $service->open(ConflictKind::K4, 'schedule', 9);

        $this->assertSame([], $service->options(ConflictKind::K4));
        $this->assertCount(1, $service->openCases());
        $this->assertSame([], $service->openCases()->first()->options);

        try {
            $service->resolve($case->id, 'A', $admin);
            $this->fail('Resolve tanpa handler seharusnya ditolak.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('Opsi belum tersedia', $exception->getMessage());
        }

        $this->assertNull($case->fresh()->resolved_at);
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'conflict_resolved')->count());
    }

    public function test_kegagalan_apply_membatalkan_seluruh_transaksi_dan_kasus_tetap_terbuka(): void
    {
        $handler = $this->registerHandler();
        $handler->failOnApply = true;
        $service = app(ConflictCaseService::class);
        $admin = $this->admin();
        $case = $service->open(ConflictKind::K1, 'schedule', 10);

        try {
            $service->resolve($case->id, 'A', $admin);
            $this->fail('Kegagalan apply seharusnya dilempar.');
        } catch (RuntimeException $exception) {
            $this->assertSame('apply gagal', $exception->getMessage());
        }

        $fresh = $case->fresh();
        $this->assertNull($fresh->chosen_option);
        $this->assertNull($fresh->resolved_by);
        $this->assertNull($fresh->resolved_at);
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'conflict_resolved')->count());
        $this->assertCount(1, $service->openCases());
    }

    public function test_open_menolak_k10_dan_k12_sebagai_aturan_tetap(): void
    {
        $service = app(ConflictCaseService::class);

        foreach ([ConflictKind::K10, ConflictKind::K12] as $kind) {
            try {
                $service->open($kind, 'schedule', 1);
                $this->fail("Open {$kind->value} seharusnya ditolak.");
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('aturan tetap', $exception->getMessage());
            }
        }

        $this->assertDatabaseCount('conflict_cases', 0);
        $this->assertNull($service->defaultOption(ConflictKind::K10));
        $this->assertNull($service->defaultOption(ConflictKind::K12));
    }

    public function test_endpoint_resolve_hanya_admin_dan_menyelesaikan_kasus(): void
    {
        $handler = $this->registerHandler();
        $service = app(ConflictCaseService::class);
        $admin = $this->admin();
        $case = $service->open(ConflictKind::K1, 'schedule', 11);

        $this->post("/perlu-ditinjau/bentrok/{$case->id}/selesaikan", ['option' => 'A'])
            ->assertRedirect(route('login'));

        $developer = User::query()->create([
            'name' => 'Developer',
            'email' => 'dev@contoh.test',
            'role' => 'developer',
        ]);

        $this->actingAs($developer)
            ->post("/perlu-ditinjau/bentrok/{$case->id}/selesaikan", ['option' => 'A'])
            ->assertStatus(403);

        $this->assertSame(0, $handler->applyCalls);
        $this->assertNull($case->fresh()->resolved_at);

        $this->actingAs($admin)
            ->from('/perlu-ditinjau?tab=bentrok')
            ->post("/perlu-ditinjau/bentrok/{$case->id}/selesaikan", [
                'option' => 'A',
                'note' => 'disetujui admin',
            ])
            ->assertRedirect('/perlu-ditinjau?tab=bentrok')
            ->assertSessionHas('status', 'Kasus bentrok diselesaikan.');

        $this->assertSame(1, $handler->applyCalls);
        $this->assertSame('A', $case->fresh()->chosen_option);
        $this->assertSame($admin->id, $case->fresh()->resolved_by);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'conflict_resolved')->count());

        $this->actingAs($admin)
            ->from('/perlu-ditinjau?tab=bentrok')
            ->post("/perlu-ditinjau/bentrok/{$case->id}/selesaikan", ['option' => 'A'])
            ->assertSessionHas('error', 'Kasus bentrok sudah diselesaikan.');
        $this->assertSame(1, $handler->applyCalls);
    }

    private function registerHandler(): FakeConflictHandler
    {
        $handler = new FakeConflictHandler;
        app(ConflictRegistry::class)->register($handler);

        return $handler;
    }

    private function admin(): User
    {
        return User::query()->create([
            'name' => 'Admin Uji',
            'email' => 'admin@contoh.test',
            'role' => 'admin',
        ]);
    }
}

class FakeConflictHandler implements ConflictHandler
{
    public int $applyCalls = 0;

    public ?string $lastOption = null;

    public ?string $lastActor = null;

    public bool $failOnApply = false;

    public function kind(): string
    {
        return 'K1';
    }

    /**
     * @return array<string, string>
     */
    public function options(): array
    {
        return [
            'A' => 'Tanya dengan tombol',
            'B' => 'Ubah entri lama',
            'C' => 'Menunggu konfirmasi',
        ];
    }

    public function defaultOption(): string
    {
        return 'A';
    }

    public function apply(ConflictCase $case, string $option, string $actor): void
    {
        if ($this->failOnApply) {
            throw new RuntimeException('apply gagal');
        }

        $this->applyCalls++;
        $this->lastOption = $option;
        $this->lastActor = $actor;
    }
}
