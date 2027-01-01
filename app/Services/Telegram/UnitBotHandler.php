<?php

namespace App\Services\Telegram;

use App\Enums\UnitNoteChannel;
use App\Enums\UnitStatus;
use App\Models\IncomingMessage;
use App\Models\TelegramUser;
use App\Models\Unit;
use App\Services\Audit\VersionMismatchException;
use App\Services\Messaging\Outbox;
use App\Services\Units\UnitNoteService;
use App\Services\Units\UnitService;
use InvalidArgumentException;

final class UnitBotHandler
{
    private const USAGE = "Format perintah unit:\n"
        ."unit U-1 - lihat ringkasan unit\n"
        ."unit U-1 dikerjakan - ubah status unit\n"
        ."unit U-1 kurang charger - tambah barang kurang\n"
        ."unit U-1 lebih tas - tambah barang lebih\n"
        ."unit U-1 catatan teks catatan - tambah catatan internal\n"
        .'unit U-1 disetujui 350000 via whatsapp - catat persetujuan biaya';

    public function __construct(
        private readonly UnitService $units,
        private readonly UnitNoteService $notes,
        private readonly Outbox $outbox,
    ) {}

    public function handle(IncomingMessage $message): bool
    {
        if ($message->update_type !== 'message' || $message->update_kind !== 'text') {
            return false;
        }

        $text = trim((string) ($message->raw_text ?? ''));

        if (preg_match('/^\/?unit(?:\s|$)/iu', $text) !== 1) {
            return false;
        }

        $registered = TelegramUser::query()
            ->where('telegram_id', $message->telegram_id)
            ->whereNull('revoked_at')
            ->exists();

        if (! $registered) {
            return true;
        }

        $reply = $this->dispatch($message, $text);

        $this->outbox->enqueue(
            "unit:{$message->update_id}:reply",
            (int) ($message->chat_id ?? $message->telegram_id),
            'teks',
            ['text' => $reply['text']],
            (int) $message->telegram_id,
        );

        return true;
    }

    /**
     * @return array{text: string}
     */
    public function dispatch(IncomingMessage $message, string $text): array
    {
        if (preg_match('/^\/?unit(?:\s+(.*))?$/isu', $text, $match) !== 1) {
            return ['text' => self::USAGE];
        }

        $rest = trim((string) ($match[1] ?? ''));

        if ($rest === '') {
            return ['text' => self::USAGE];
        }

        if (preg_match('/^([A-Za-z]+-\d+)(?:\s+(.*))?$/isu', $rest, $parts) !== 1) {
            return ['text' => "Kode unit tidak dikenali. Contoh: unit U-1\n\n".self::USAGE];
        }

        $code = strtoupper($parts[1]);
        $remainder = trim((string) ($parts[2] ?? ''));
        $unit = Unit::query()
            ->with('client:id,name')
            ->whereRaw('upper(code) = ?', [$code])
            ->first();

        if (! $unit instanceof Unit) {
            return ['text' => "Unit {$code} tidak ditemukan."];
        }

        if ($remainder === '') {
            return ['text' => $this->summary($unit)];
        }

        $actor = $this->actor($message);

        $status = $this->parseStatus($remainder);

        if ($status instanceof UnitStatus) {
            return $this->transition($unit, $status, $actor);
        }

        if (preg_match('/^kurang(?:\s+(.*))?$/isu', $remainder, $itemMatch) === 1) {
            return $this->addChecklistItem($unit, 'kurang', trim((string) ($itemMatch[1] ?? '')), $actor);
        }

        if (preg_match('/^lebih(?:\s+(.*))?$/isu', $remainder, $itemMatch) === 1) {
            return $this->addChecklistItem($unit, 'lebih', trim((string) ($itemMatch[1] ?? '')), $actor);
        }

        if (preg_match('/^catatan(?:\s+(.*))?$/isu', $remainder, $noteMatch) === 1) {
            return $this->addNote($unit, trim((string) ($noteMatch[1] ?? '')), $actor);
        }

        if (preg_match('/^disetujui(?:\s+(.*))?$/isu', $remainder, $approvalMatch) === 1) {
            return $this->recordApproval($unit, trim((string) ($approvalMatch[1] ?? '')), $actor);
        }

        return ['text' => "Perintah unit tidak dikenali.\n\n".self::USAGE];
    }

    private function summary(Unit $unit): string
    {
        $checklist = is_array($unit->checklist) ? $unit->checklist : [];
        $kurang = is_array($checklist['kurang'] ?? null) ? array_values(array_map('strval', $checklist['kurang'])) : [];
        $lebih = is_array($checklist['lebih'] ?? null) ? array_values(array_map('strval', $checklist['lebih'])) : [];
        $client = $unit->relationLoaded('client') ? $unit->client : null;
        $approval = $unit->statusLogs()
            ->whereNotNull('approved_amount')
            ->orderByDesc('id')
            ->first();

        $lines = [
            "Unit {$unit->code} — {$unit->status->label()}",
        ];

        if ($client !== null) {
            $lines[] = "Klien: {$client->name}";
        }

        $lines[] = 'Checklist kurang: '.($kurang === [] ? '-' : implode(', ', $kurang));
        $lines[] = 'Checklist lebih: '.($lebih === [] ? '-' : implode(', ', $lebih));

        if ($approval !== null) {
            $channel = $approval->channel instanceof UnitNoteChannel ? $approval->channel->value : '-';
            $lines[] = 'Persetujuan terakhir: Rp '.number_format((int) $approval->approved_amount, 0, ',', '.')." via {$channel}";
        } else {
            $lines[] = 'Persetujuan terakhir: belum ada';
        }

        return implode("\n", $lines);
    }

    /**
     * @return array{text: string}
     */
    private function transition(Unit $unit, UnitStatus $target, string $actor): array
    {
        try {
            $updated = $this->units->transition(
                $unit,
                $target,
                (int) $unit->version,
                $actor,
                'bot',
            );
        } catch (VersionMismatchException) {
            return ['text' => 'Data unit sudah berubah. Muat ulang lalu coba lagi.'];
        } catch (InvalidArgumentException $exception) {
            return ['text' => $exception->getMessage()];
        }

        return ['text' => "Unit {$updated->code} sekarang: {$updated->status->label()}."];
    }

    /**
     * @return array{text: string}
     */
    private function addChecklistItem(Unit $unit, string $bucket, string $item, string $actor): array
    {
        if ($item === '') {
            return ['text' => "Sebutkan barang yang ditambahkan. Contoh: unit {$unit->code} {$bucket} charger"];
        }

        try {
            $updated = $this->units->addChecklistItem(
                $unit,
                $bucket,
                $item,
                (int) $unit->version,
                $actor,
                'bot',
            );
        } catch (VersionMismatchException) {
            return ['text' => 'Data unit sudah berubah. Muat ulang lalu coba lagi.'];
        } catch (InvalidArgumentException $exception) {
            return ['text' => $exception->getMessage()];
        }

        $label = $bucket === 'kurang' ? 'Barang kurang' : 'Barang lebih';
        $items = is_array($updated->checklist[$bucket] ?? null) ? $updated->checklist[$bucket] : [];

        return ['text' => "{$label} unit {$updated->code} ditambahkan: {$item}. Daftar: ".implode(', ', $items).'.'];
    }

    /**
     * @return array{text: string}
     */
    private function addNote(Unit $unit, string $body, string $actor): array
    {
        if ($body === '') {
            return ['text' => "Tulis isi catatan. Contoh: unit {$unit->code} catatan layar retak"];
        }

        try {
            $this->notes->addNote($unit, $body, false, $actor);
        } catch (InvalidArgumentException $exception) {
            return ['text' => $exception->getMessage()];
        }

        return ['text' => "Catatan internal unit {$unit->code} ditambahkan."];
    }

    /**
     * @return array{text: string}
     */
    private function recordApproval(Unit $unit, string $payload, string $actor): array
    {
        if (preg_match('/^([^\s]+)\s+via\s+(.+)$/iu', $payload, $match) !== 1) {
            return ['text' => "Format persetujuan salah. Contoh: unit {$unit->code} disetujui 350000 via whatsapp"];
        }

        $amount = $this->parseAmount($match[1]);

        if ($amount === null) {
            return ['text' => 'Nominal persetujuan harus berupa angka rupiah bulat, misalnya 350000.'];
        }

        $channel = $this->parseChannel($match[2]);

        if (! $channel instanceof UnitNoteChannel) {
            return ['text' => 'Saluran persetujuan tidak dikenal. Pilih: telegram, whatsapp, tatap_muka, telepon, lainnya.'];
        }

        try {
            $this->units->recordApproval($unit, $amount, $channel, $actor);
        } catch (InvalidArgumentException $exception) {
            return ['text' => $exception->getMessage()];
        }

        $formatted = 'Rp '.number_format($amount, 0, ',', '.');

        return ['text' => "Persetujuan unit {$unit->code} dicatat: {$formatted} via {$channel->value}."];
    }

    private function parseStatus(string $value): ?UnitStatus
    {
        $normalized = strtolower(trim($value));
        $normalized = str_replace(['_', '-'], ' ', $normalized);
        $normalized = trim((string) preg_replace('/\s+/', ' ', $normalized));

        return match ($normalized) {
            'diterima' => UnitStatus::Diterima,
            'diagnosa' => UnitStatus::Diagnosa,
            'persetujuan', 'menunggu persetujuan' => UnitStatus::MenungguPersetujuan,
            'dikerjakan' => UnitStatus::Dikerjakan,
            'selesai' => UnitStatus::Selesai,
            'diambil' => UnitStatus::Diambil,
            default => null,
        };
    }

    private function parseAmount(string $value): ?int
    {
        $normalized = trim($value);
        $normalized = (string) preg_replace('/^rp\.?\s*/iu', '', $normalized);

        if (preg_match('/^\d{1,3}(?:\.\d{3})+$/', $normalized) === 1) {
            $normalized = str_replace('.', '', $normalized);
        }

        if (preg_match('/^\d{1,15}$/', $normalized) !== 1) {
            return null;
        }

        return (int) $normalized;
    }

    private function parseChannel(string $value): ?UnitNoteChannel
    {
        $normalized = strtolower(trim($value));
        $normalized = str_replace([' ', '-'], '_', $normalized);
        $normalized = trim((string) preg_replace('/_+/', '_', $normalized));

        return match ($normalized) {
            'telegram' => UnitNoteChannel::Telegram,
            'whatsapp', 'wa' => UnitNoteChannel::Whatsapp,
            'tatap_muka' => UnitNoteChannel::TatapMuka,
            'telepon' => UnitNoteChannel::Telepon,
            'lainnya' => UnitNoteChannel::Lainnya,
            default => null,
        };
    }

    private function actor(IncomingMessage $message): string
    {
        $name = TelegramUser::query()
            ->where('telegram_id', $message->telegram_id)
            ->value('chat_name');

        if (is_string($name) && trim($name) !== '') {
            return trim($name);
        }

        return (string) $message->telegram_id;
    }
}
