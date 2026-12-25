<?php

namespace App\Console\Commands\Gate;

use App\Models\TelegramUser;
use App\Services\Gate\GateSummaryFormatter;
use App\Services\Messaging\ChannelInterface;
use App\Services\Messaging\OutgoingMessage;
use App\Services\Parser\Header\ConversationHeaderParser;
use App\Services\Parser\Header\HeaderContext;
use App\Services\Parser\Header\HeaderParseException;
use App\Support\Wib;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use JsonException;
use SergiX44\Nutgram\Nutgram;
use Throwable;

class EchoBotCommand extends Command
{
    public const OFFSET_KEY = 'telegram.gate_offset';

    protected $signature = 'gate:echo
        {--once : Ambil satu batch lalu berhenti}
        {--limit= : Jumlah update per batch (1-100)}
        {--timeout= : Timeout long polling dalam detik (0-60)}
        {--technician=* : Nama teknisi untuk pengenalan peran}
        {--date-order= : Urutan tanggal HP teknisi (dmy atau mdy)}';

    protected $description = 'Bot tiruan Fase 0: membalas ringkasan header tanpa memanggil AI dan tanpa menyimpan entri.';

    public function handle(
        ConversationHeaderParser $parser,
        GateSummaryFormatter $formatter,
        ChannelInterface $channel,
    ): int {
        $bot = app(Nutgram::class);
        $once = (bool) $this->option('once');
        $limit = $this->intOption($this->option('limit'), (int) config('telegram.polling.limit', 100), 1, 100);
        $timeout = $this->intOption($this->option('timeout'), (int) config('telegram.polling.timeout', 25), 0, 60);
        $sleepMs = max(0, (int) config('telegram.polling.sleep_ms', 250));
        $technicianNames = array_values(array_filter(array_map(
            static fn (mixed $name): string => trim((string) $name),
            (array) $this->option('technician'),
        )));
        $dateOrderOption = $this->option('date-order');
        $dateOrder = is_string($dateOrderOption) && trim($dateOrderOption) !== ''
            ? strtolower(trim($dateOrderOption))
            : null;

        if ($dateOrder !== null && ! in_array($dateOrder, ['dmy', 'mdy'], true)) {
            $this->error('--date-order harus dmy atau mdy.');

            return self::FAILURE;
        }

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
            $maxUpdateId = null;

            foreach ($batch as $update) {
                $data = $this->toArray($update);

                if ($data === null || ! is_int($data['update_id'] ?? null)) {
                    continue;
                }

                $updateId = $data['update_id'];

                try {
                    $this->replyToUpdate($data, $parser, $formatter, $channel, $technicianNames, $dateOrder);
                } catch (Throwable $exception) {
                    $this->logError('Update '.$updateId.' gagal dibalas: '.$exception->getMessage());
                }

                $maxUpdateId = $maxUpdateId === null ? $updateId : max($maxUpdateId, $updateId);
            }

            if ($maxUpdateId !== null) {
                $this->saveOffset($maxUpdateId + 1);
            }

            if ($once) {
                return self::SUCCESS;
            }

            if ($batch === []) {
                $this->sleepMs($sleepMs);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $update
     * @param  list<string>  $technicianNames
     */
    private function replyToUpdate(
        array $update,
        ConversationHeaderParser $parser,
        GateSummaryFormatter $formatter,
        ChannelInterface $channel,
        array $technicianNames,
        ?string $dateOrder,
    ): void {
        $message = is_array($update['message'] ?? null) ? $update['message'] : null;

        if ($message === null) {
            return;
        }

        $from = is_array($message['from'] ?? null) ? $message['from'] : [];
        $telegramId = filter_var($from['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($telegramId === false) {
            return;
        }

        $registered = TelegramUser::query()
            ->where('telegram_id', $telegramId)
            ->whereNull('revoked_at')
            ->exists();

        if (! $registered) {
            return;
        }

        $chat = is_array($message['chat'] ?? null) ? $message['chat'] : [];
        $chatId = filter_var($chat['id'] ?? $telegramId, FILTER_VALIDATE_INT);

        if ($chatId === false) {
            return;
        }

        $text = $message['text'] ?? null;

        if (! is_string($text) || trim($text) === '') {
            $channel->sendText(OutgoingMessage::text($chatId, 'Mode gate hanya membaca pesan teks.'));

            return;
        }

        $ctx = new HeaderContext(
            receivedAt: Wib::now(),
            technicianNames: $technicianNames,
            phoneDateOrder: $dateOrder,
        );

        try {
            $conversation = $parser->parse($text, $ctx);
            $reply = $formatter->format($conversation);
        } catch (HeaderParseException $exception) {
            $reply = 'Gagal membaca header: '.$exception->getMessage();
        }

        $channel->sendText(OutgoingMessage::text($chatId, $reply));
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
