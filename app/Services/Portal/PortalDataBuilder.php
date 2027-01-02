<?php

namespace App\Services\Portal;

use App\Enums\DocumentStatus;
use App\Enums\UnitStatus;
use App\Models\AccessToken;
use App\Models\Client;
use App\Models\Document;
use App\Models\Schedule;
use App\Models\Unit;
use App\Services\Clients\ClientMergeService;
use App\Support\Wib;
use Carbon\CarbonInterface;
use RuntimeException;

/**
 * Builder data portal klien baca-saja (T-058/T-060).
 *
 * Tidak menyediakan aksi tulis atau persetujuan klien; persetujuan estimasi
 * dicatat manual oleh teknisi/admin dan fitur tulis portal di luar lingkup.
 */
class PortalDataBuilder
{
    private const HIDDEN_DOCUMENT_STATUSES = [
        DocumentStatus::Draft->value,
        DocumentStatus::Dibatalkan->value,
        DocumentStatus::Ditolak->value,
        DocumentStatus::Kedaluwarsa->value,
    ];

    public function __construct(
        private readonly ClientMergeService $clients,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function forToken(AccessToken $token): array
    {
        if ($token->unit_id !== null) {
            $unit = Unit::query()->findOrFail($token->unit_id);

            return $this->forUnit($unit);
        }

        if ($token->schedule_id !== null) {
            $schedule = Schedule::query()->findOrFail($token->schedule_id);

            return $this->forSchedule($schedule);
        }

        throw new RuntimeException('Token portal tidak memiliki subjek.');
    }

    /**
     * @return array<string, mixed>
     */
    public function forUnit(Unit $unit): array
    {
        $client = Client::query()->findOrFail($unit->client_id);
        $notes = $unit->notes()
            ->where('client_visible', true)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['body', 'created_at'])
            ->map(fn ($note): array => [
                'body' => (string) $note->body,
                'created_at' => $this->wibIso($note->created_at),
            ])
            ->all();

        $checklist = is_array($unit->checklist) ? $unit->checklist : [];

        return [
            'type' => 'unit',
            'unit' => [
                'code' => (string) $unit->code,
                'status' => $unit->status->value,
                'status_label' => $unit->status->label(),
                'steps' => array_map(
                    static fn (UnitStatus $status): array => [
                        'value' => $status->value,
                        'label' => $status->label(),
                    ],
                    UnitStatus::cases(),
                ),
                'checklist' => [
                    'bawaan' => $this->stringList($checklist['bawaan'] ?? []),
                    'kurang' => $this->stringList($checklist['kurang'] ?? []),
                    'lebih' => $this->stringList($checklist['lebih'] ?? []),
                ],
                'collected_at' => $this->wibIso($unit->collected_at),
            ],
            'notes' => $notes,
            'documents' => $this->documentsForClient($client),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function forSchedule(Schedule $schedule): array
    {
        $client = Client::query()->findOrFail($schedule->client_id);
        $startsAt = $schedule->starts_at;

        return [
            'type' => 'schedule',
            'schedule' => [
                'code' => (string) $schedule->code,
                'date' => $startsAt?->copy()->setTimezone(Wib::TIMEZONE)->format('Y-m-d'),
                'starts_at' => $this->wibIso($startsAt),
                'window_end' => $this->wibIso($schedule->window_end),
                'job_type' => $schedule->job_type->value,
                'location' => $schedule->location,
                'status' => $schedule->status->value,
            ],
            'documents' => $this->documentsForClient($client),
        ];
    }

    /**
     * @return list<array{id: int, number: string, type: string, issued_on: string|null, subject: string|null, status: string}>
     */
    private function documentsForClient(Client $client): array
    {
        $clientIds = $this->clients->historyClientIds($client);

        return Document::query()
            ->whereIn('client_id', $clientIds)
            ->whereNotNull('number')
            ->whereNotIn('status', self::HIDDEN_DOCUMENT_STATUSES)
            ->orderByDesc('issued_on')
            ->orderByDesc('id')
            ->get(['id', 'number', 'type', 'issued_on', 'subject', 'status'])
            ->map(fn (Document $document): array => [
                'id' => (int) $document->id,
                'number' => (string) $document->number,
                'type' => $document->type->value,
                'issued_on' => $document->issued_on?->format('Y-m-d'),
                'subject' => $document->subject,
                'status' => $document->status->value,
            ])
            ->all();
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return array_values(array_map(
            static fn (mixed $item): string => (string) $item,
            array_filter($value, static fn (mixed $item): bool => is_string($item)),
        ));
    }

    private function wibIso(?CarbonInterface $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return Wib::fromUtc($value)->toIso8601String();
    }
}
