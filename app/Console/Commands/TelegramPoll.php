<?php

namespace App\Console\Commands;

use App\Services\Telegram\UpdateIntake;
use App\Support\TelegramMode;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use JsonException;
use SergiX44\Nutgram\Nutgram;
use Throwable;

class TelegramPoll extends Command
{
    public const OFFSET_KEY = 'telegram.poll_offset';

    protected $signature = 'telegram:poll
        {--once : Ambil satu batch lalu berhenti}
        {--limit= : Jumlah update per batch (1-100)}
        {--timeout= : Timeout long polling dalam detik (0-60)}';

    protected $description = 'Mengambil update Telegram dengan long polling dan memasukkannya lewat UpdateIntake.';

    public function handle(UpdateIntake $intake): int
    {
        if (! TelegramMode::isPolling()) {
            $this->error('Mode Telegram bukan polling; hentikan proses polling atau ubah TELEGRAM_MODE.');

            return self::FAILURE;
        }

        $bot = app(Nutgram::class);

        $once = (bool) $this->option('once');
        $limit = $this->intOption($this->option('limit'), (int) config('telegram.polling.limit', 100), 1, 100);
        $timeout = $this->intOption($this->option('timeout'), (int) config('telegram.polling.timeout', 25), 0, 60);
        $sleepMs = max(0, (int) config('telegram.polling.sleep_ms', 250));

        while (true) {
            try {
                $updates = $bot->getUpdates(
                    offset: $this->readOffset(),
                    limit: $limit,
                    timeout: $timeout,
                );
            } catch (Throwable $exception) {
                $this->logError('getUpdates gagal: '.$exception->getMessage());

                if ($once) {
                    return self::FAILURE;
                }

                $this->sleepMs(max($sleepMs, 1000));

                continue;
            }

            $batch = is_array($updates) ? $updates : [];
            $result = $this->processBatch($batch, $intake);

            if ($result['offset'] !== null) {
                $this->saveOffset($result['offset']);
            }

            if ($once) {
                return $result['failed'] ? self::FAILURE : self::SUCCESS;
            }

            if ($result['failed']) {
                $this->sleepMs(max($sleepMs, 1000));

                continue;
            }

            if ($batch === []) {
                $this->sleepMs($sleepMs);
            }
        }
    }

    /**
     * @param  list<mixed>  $batch
     * @return array{offset: ?int, failed: bool}
     */
    private function processBatch(array $batch, UpdateIntake $intake): array
    {
        $maxUpdateId = null;
        $failed = false;

        foreach ($batch as $update) {
            $data = $this->toArray($update);

            if ($data === null) {
                continue;
            }

            $updateId = $data['update_id'] ?? null;

            if (! is_int($updateId)) {
                continue;
            }

            try {
                $intake->handle($data);
            } catch (Throwable $exception) {
                $this->logError('Update '.$updateId.' gagal diproses: '.$exception->getMessage());
                $failed = true;
                break;
            }

            if ($maxUpdateId === null || $updateId > $maxUpdateId) {
                $maxUpdateId = $updateId;
            }
        }

        return [
            'offset' => $maxUpdateId === null ? null : $maxUpdateId + 1,
            'failed' => $failed,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function toArray(mixed $update): ?array
    {
        if (is_object($update) && method_exists($update, 'toArray')) {
            $data = $update->toArray();

            return is_array($data) ? $data : null;
        }

        return is_array($update) ? $update : null;
    }

    private function readOffset(): ?int
    {
        $raw = DB::table('settings')->where('key', self::OFFSET_KEY)->value('value');

        if ($raw === null) {
            return null;
        }

        try {
            $value = json_decode((string) $raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_int($value) && $value >= 0 ? $value : null;
    }

    private function saveOffset(int $offset): void
    {
        DB::table('settings')->updateOrInsert(
            ['key' => self::OFFSET_KEY],
            ['value' => json_encode($offset, JSON_THROW_ON_ERROR)],
        );
    }

    private function intOption(mixed $value, int $default, int $min, int $max): int
    {
        if (! is_numeric($value)) {
            return max($min, min($max, $default));
        }

        return max($min, min($max, (int) $value));
    }

    private function sleepMs(int $milliseconds): void
    {
        if ($milliseconds > 0) {
            usleep($milliseconds * 1000);
        }
    }

    private function logError(string $message): void
    {
        $token = trim((string) config('services.telegram.bot_token'));

        if ($token !== '') {
            $message = str_replace($token, '[REDACTED]', $message);
        }

        $message = (string) preg_replace('/\b\d{5,}:[A-Za-z0-9_-]{10,}\b/', '[REDACTED]', $message);

        $this->error($message);
    }
}
