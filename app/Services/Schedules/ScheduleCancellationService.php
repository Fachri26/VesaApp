<?php

namespace App\Services\Schedules;

use App\Enums\EntryType;
use App\Models\Schedule;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Audit\EntryWriter;
use App\Services\Entries\ReferencedEntryGuard;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ScheduleCancellationService
{
    public function __construct(
        private readonly EntryWriter $entries,
        private readonly AuditLogger $audit,
        private readonly ReferencedEntryGuard $guard,
    ) {}

    public function cancel(Schedule $schedule, int $expectedVersion, ?string $reason, User $actor): Schedule
    {
        $cleanReason = $reason !== null ? trim($reason) : null;

        if ($cleanReason === null || $cleanReason === '') {
            throw ValidationException::withMessages([
                'reason' => 'Alasan pembatalan wajib diisi.',
            ]);
        }

        return DB::transaction(function () use ($schedule, $expectedVersion, $cleanReason, $actor): Schedule {
            $locked = Schedule::query()->withTrashed()->whereKey($schedule->id)->lockForUpdate()->firstOrFail();

            if ($locked->trashed() || $locked->status->value === 'dibatalkan') {
                throw ValidationException::withMessages([
                    'document' => "Jadwal {$locked->code} sudah dibatalkan.",
                ]);
            }

            $documents = $this->guard->referencingDocuments(EntryType::Schedule, (int) $locked->id);
            $before = [
                'code' => $locked->code,
                'status' => $locked->status->value,
                'client_id' => $locked->client_id,
                'starts_at' => $locked->starts_at?->toIso8601String(),
            ];

            /** @var Schedule $updated */
            $updated = $this->entries->update(
                $locked,
                $expectedVersion,
                [
                    'status' => 'dibatalkan',
                    'deleted_at' => CarbonImmutable::now('UTC'),
                ],
                $actor->email,
                'admin',
            );

            if ($documents !== []) {
                $numbers = array_values(array_filter(array_map(
                    static fn (array $document): ?string => $document['number'],
                    $documents,
                ), static fn (?string $number): bool => $number !== null && $number !== ''));

                $this->audit->log(
                    $actor->email,
                    'entry_cancelled_referenced',
                    [
                        'reason' => $cleanReason,
                        'documents' => $numbers,
                        'before' => $before,
                    ],
                    'schedule',
                    (int) $locked->id,
                );
            }

            return $updated;
        });
    }
}
