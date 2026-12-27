<?php

namespace App\Services\Replay;

use App\Enums\EntryType;
use Carbon\CarbonImmutable;

final readonly class ReplayPreview
{
    public function __construct(
        public ?int $entryId,
        public EntryType $entryType,
        public int $entryVersion,
        public int $parseResultId,
        public string $payloadHash,
        public ReplayDiff $diff,
        public CarbonImmutable $expiresAt,
        public bool $typeChanged = false,
        public ?int $conflictCaseId = null,
        public ?int $pesanMasukId = null,
    ) {}

    /**
     * DTO minimal yang aman dikirim ke sesi/klien: tanpa raw_text, masked_text, atau PII mentah.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'entry_id' => $this->entryId,
            'entry_type' => $this->entryType->value,
            'entry_version' => $this->entryVersion,
            'parse_result_id' => $this->parseResultId,
            'payload_hash' => $this->payloadHash,
            'diff' => $this->diff->toArray(),
            'expires_at' => $this->expiresAt->toIso8601String(),
            'type_changed' => $this->typeChanged,
            'conflict_case_id' => $this->conflictCaseId,
            'pesan_masuk_id' => $this->pesanMasukId,
        ];
    }

    public static function tryFromArray(mixed $data): ?self
    {
        if (! is_array($data)) {
            return null;
        }

        $entryType = EntryType::tryFrom((string) ($data['entry_type'] ?? ''));

        if ($entryType === null) {
            return null;
        }

        $parseResultId = (int) ($data['parse_result_id'] ?? 0);

        if ($parseResultId <= 0 || ! is_string($data['expires_at'] ?? null) || $data['expires_at'] === '') {
            return null;
        }

        $diff = is_array($data['diff'] ?? null)
            ? ReplayDiff::fromArray($data['diff'])
            : new ReplayDiff;

        return new self(
            isset($data['entry_id']) && $data['entry_id'] !== null ? (int) $data['entry_id'] : null,
            $entryType,
            (int) ($data['entry_version'] ?? 0),
            $parseResultId,
            (string) ($data['payload_hash'] ?? ''),
            $diff,
            CarbonImmutable::parse((string) $data['expires_at'], 'UTC')->setTimezone('UTC'),
            (bool) ($data['type_changed'] ?? false),
            isset($data['conflict_case_id']) && $data['conflict_case_id'] !== null ? (int) $data['conflict_case_id'] : null,
            isset($data['pesan_masuk_id']) && $data['pesan_masuk_id'] !== null ? (int) $data['pesan_masuk_id'] : null,
        );
    }
}
