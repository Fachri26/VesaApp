<?php

namespace Tests\Feature\Queue;

use App\Models\IncomingMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class QueueSweepTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_sweep_requeues_expired_lease_and_fails_exhausted_rows(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-24 10:00:00', 'UTC'));

        $retry = $this->createMessage(1, 'diproses', 1, Carbon::parse('2026-12-24 09:59:00', 'UTC'));
        $exhausted = $this->createMessage(2, 'diproses', 3, Carbon::parse('2026-12-24 09:59:00', 'UTC'));
        $fresh = $this->createMessage(3, 'diproses', 1, Carbon::parse('2026-12-24 10:05:00', 'UTC'));

        $this->artisan('queue:sweep')->assertSuccessful();

        $this->assertDatabaseHas('pesan_masuk', [
            'id' => $retry->id,
            'status' => 'menunggu',
            'lease_until' => null,
        ]);
        $this->assertDatabaseHas('pesan_masuk', [
            'id' => $exhausted->id,
            'status' => 'gagal',
            'lease_until' => null,
            'last_error' => 'lease_expired',
        ]);
        $this->assertDatabaseHas('pesan_masuk', [
            'id' => $fresh->id,
            'status' => 'diproses',
        ]);
    }

    private function createMessage(int $updateId, string $status, int $attempts, Carbon $leaseUntil): IncomingMessage
    {
        return IncomingMessage::query()->create([
            'update_id' => $updateId,
            'update_type' => 'message',
            'update_kind' => 'text',
            'telegram_id' => 1001,
            'chat_id' => 1001,
            'raw_text' => 'Pesan uji',
            'status' => $status,
            'attempts' => $attempts,
            'lease_until' => $leaseUntil,
            'available_at' => Carbon::parse('2026-12-24 09:00:00', 'UTC'),
            'received_at' => Carbon::parse('2026-12-24 09:00:00', 'UTC'),
        ]);
    }
}
