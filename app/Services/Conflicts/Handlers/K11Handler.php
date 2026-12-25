<?php

namespace App\Services\Conflicts\Handlers;

use App\Enums\ConflictKind;
use App\Exceptions\Documents\DocumentLockedException;
use App\Exceptions\Documents\InvalidTransitionException;
use App\Models\ConflictCase;
use App\Models\Document;
use App\Services\Conflicts\ConflictHandler;
use App\Services\Documents\DocumentUnlockService;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class K11Handler implements ConflictHandler
{
    public function __construct(
        private readonly DocumentUnlockService $unlocks,
    ) {}

    public function kind(): string
    {
        return ConflictKind::K11->value;
    }

    /**
     * @return array<string, string>
     */
    public function options(): array
    {
        return [
            'A' => 'Buka kunci dokumen dengan alasan',
            'B' => 'Ganti dengan dokumen baru dan batalkan yang lama',
        ];
    }

    public function defaultOption(): string
    {
        return 'A';
    }

    public function apply(ConflictCase $case, string $option, string $actor): void
    {
        if ($option !== 'A' && $option !== 'B') {
            return;
        }

        $proposed = is_array($case->proposed) ? $case->proposed : [];
        $documentId = (int) ($proposed['document_id'] ?? 0);
        $reason = trim((string) ($proposed['reason'] ?? ''));

        if ($documentId < 1 || $reason === '') {
            throw new InvalidArgumentException('Data dokumen atau alasan pada kasus K11 tidak lengkap.');
        }

        $document = Document::query()->find($documentId);

        if (! $document instanceof Document) {
            throw new InvalidArgumentException('Dokumen pada kasus K11 tidak ditemukan.');
        }

        try {
            if ($option === 'A') {
                $this->unlocks->unlock($document, $reason, $actor);
            } else {
                $this->unlocks->replaceWithNewDocument($document, $actor, $reason);
            }
        } catch (ValidationException $exception) {
            $messages = collect($exception->errors())->flatten()->implode(' ');

            throw new InvalidArgumentException($messages !== '' ? $messages : 'Data K11 tidak valid.', 0, $exception);
        } catch (DocumentLockedException|InvalidTransitionException $exception) {
            throw new InvalidArgumentException($exception->getMessage(), 0, $exception);
        }
    }
}
