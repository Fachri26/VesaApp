<?php

namespace App\Services\Schedules;

use App\Enums\ScheduleStatus;
use App\Models\Schedule;
use App\Models\User;
use App\Services\Audit\EntryWriter;
use App\Services\Settings\Settings;
use App\Support\Wib;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

final class ScheduleService
{
    public function __construct(
        private readonly EntryWriter $entries,
        private readonly EntryCodeGenerator $codes,
        private readonly ConflictDetector $detector,
        private readonly ScheduleCancellationService $cancellations,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @return array{schedule: Schedule, conflicts: Collection<int, Schedule>}
     */
    public function create(array $data, User $actor, bool $confirmOverlap = false): array
    {
        $attributes = $this->attributes($data);
        $candidate = new Schedule($attributes);
        $conflicts = $this->conflictsForCandidate($candidate);
        $mode = $this->conflictMode();

        $this->assertConflictAllowed($conflicts, $mode, $confirmOverlap);

        $schedule = new Schedule($attributes);
        $schedule->code = $this->codes->next('J');

        /** @var Schedule $created */
        $created = $this->entries->create($schedule, $actor->email, 'admin');
        $created->load(['client', 'contact']);

        return ['schedule' => $created, 'conflicts' => $conflicts];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{schedule: Schedule, conflicts: Collection<int, Schedule>}
     */
    public function update(Schedule $schedule, array $data, User $actor, bool $confirmOverlap = false): array
    {
        $attributes = $this->attributes($data, $schedule);
        $candidate = new Schedule(array_merge($schedule->getAttributes(), $attributes));
        $candidate->setRawAttributes(array_merge($schedule->getAttributes(), $attributes));
        $candidate->exists = true;
        $candidate->id = $schedule->id;

        $conflicts = $this->conflictsForCandidate($candidate, (int) $schedule->id);
        $mode = $this->conflictMode();

        $this->assertConflictAllowed($conflicts, $mode, $confirmOverlap);

        /** @var Schedule $updated */
        $updated = $this->entries->update(
            $schedule,
            (int) $data['version'],
            $attributes,
            $actor->email,
            'admin',
        );
        $updated->load(['client', 'contact']);

        return ['schedule' => $updated, 'conflicts' => $conflicts];
    }

    public function complete(Schedule $schedule, int $expectedVersion, User $actor): Schedule
    {
        if ($schedule->trashed() || $schedule->status->value === 'dibatalkan') {
            throw ValidationException::withMessages([
                'schedule' => "Jadwal {$schedule->code} sudah dibatalkan.",
            ]);
        }

        if ($schedule->status->value === 'belum_sepakat') {
            throw ValidationException::withMessages([
                'schedule' => "Jadwal {$schedule->code} belum sepakat dan belum dapat ditandai selesai.",
            ]);
        }

        if ($schedule->status->value === 'selesai') {
            throw ValidationException::withMessages([
                'schedule' => "Jadwal {$schedule->code} sudah selesai.",
            ]);
        }

        /** @var Schedule $updated */
        $updated = $this->entries->update(
            $schedule,
            $expectedVersion,
            [
                'status' => ScheduleStatus::Selesai->value,
                'completed_on' => Wib::today()->toDateString(),
            ],
            $actor->email,
            'admin',
        );

        return $updated->load(['client', 'contact']);
    }

    public function completeFromBot(Schedule $schedule, int $expectedVersion, string $actor): Schedule
    {
        if ($schedule->trashed() || $schedule->status->value === 'dibatalkan') {
            throw ValidationException::withMessages([
                'schedule' => "Jadwal {$schedule->code} sudah dibatalkan.",
            ]);
        }

        if ($schedule->status->value === 'belum_sepakat') {
            throw ValidationException::withMessages([
                'schedule' => "Jadwal {$schedule->code} belum sepakat dan belum dapat ditandai selesai.",
            ]);
        }

        if ($schedule->status->value === 'selesai') {
            throw ValidationException::withMessages([
                'schedule' => "Jadwal {$schedule->code} sudah selesai.",
            ]);
        }

        /** @var Schedule $updated */
        $updated = $this->entries->update(
            $schedule,
            $expectedVersion,
            [
                'status' => ScheduleStatus::Selesai->value,
                'completed_on' => Wib::today()->toDateString(),
            ],
            $actor,
            'bot',
        );

        return $updated->load(['client', 'contact']);
    }

    public function cancel(Schedule $schedule, int $expectedVersion, ?string $reason, User $actor): Schedule
    {
        $cleanReason = $reason !== null && trim($reason) !== ''
            ? trim($reason)
            : 'Dibatalkan melalui web';

        return $this->cancellations->cancel($schedule, $expectedVersion, $cleanReason, $actor);
    }

    /**
     * @return Collection<int, Schedule>
     */
    public function conflictsForCandidate(Schedule $candidate, ?int $excludeId = null): Collection
    {
        $interval = $this->detector->intervalFor($candidate);

        if ($interval === null) {
            return collect();
        }

        return $this->detector->conflictsForInterval($interval, $excludeId);
    }

    public function conflictMode(): string
    {
        $mode = (string) Settings::get('conflict.K4');

        return in_array($mode, ['A', 'B', 'C'], true) ? $mode : 'A';
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function attributes(array $data, ?Schedule $existing = null): array
    {
        $status = (string) ($data['status'] ?? ScheduleStatus::Terjadwal->value);
        $timeExact = filter_var($data['time_exact'] ?? true, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;
        $startsAt = null;
        $windowEnd = null;

        if ($status === ScheduleStatus::BelumSepakat->value) {
            $timeExact = false;
        } else {
            $date = (string) ($data['date'] ?? '');
            $startTime = (string) ($data['start_time'] ?? '');

            if ($status === ScheduleStatus::Tentatif->value) {
                $timeExact = false;
            }

            if ($timeExact) {
                $startsAt = Wib::toUtc(Wib::parse($date.' '.$startTime));
                $windowEnd = null;
            } else {
                $window = $data['window'] ?? null;
                $windows = (array) Settings::get('schedule.windows');

                if (! is_string($window) || ! isset($windows[$window]) || ! is_array($windows[$window])) {
                    throw ValidationException::withMessages([
                        'window' => 'Pilih jendela waktu pagi, siang, sore, atau malam.',
                    ]);
                }

                [$windowStart, $windowEndTime] = $windows[$window];
                $startsAt = Wib::toUtc(Wib::parse($date.' '.$windowStart));
                $windowEnd = Wib::toUtc(Wib::parse($date.' '.$windowEndTime));
            }
        }

        $reminder = array_key_exists('reminder_enabled', $data)
            ? (filter_var($data['reminder_enabled'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true)
            : ($existing?->reminder_enabled ?? true);

        $attributes = [
            'client_id' => (int) $data['client_id'],
            'contact_id' => $this->nullableId($data['contact_id'] ?? null),
            'job_type' => (string) $data['job_type'],
            'starts_at' => $startsAt?->format('Y-m-d H:i:sP'),
            'window_end' => $windowEnd?->format('Y-m-d H:i:sP'),
            'duration_min' => max(1, (int) ($data['duration_min'] ?? 60)),
            'time_exact' => $timeExact,
            'location' => $this->nullableString($data['location'] ?? null),
            'problem' => $this->nullableString($data['problem'] ?? null),
            'status' => $status,
            'reminder_enabled' => $reminder,
        ];

        if ($status === ScheduleStatus::Selesai->value) {
            $attributes['completed_on'] = $existing?->completed_on?->toDateString() ?? Wib::today()->toDateString();
        } else {
            $attributes['completed_on'] = null;
        }

        return $attributes;
    }

    /**
     * @param  Collection<int, Schedule>  $conflicts
     */
    private function assertConflictAllowed(Collection $conflicts, string $mode, bool $confirmOverlap): void
    {
        if ($conflicts->isEmpty()) {
            return;
        }

        if (in_array($mode, ['B', 'C'], true) && ! $confirmOverlap) {
            throw new ScheduleConflictException($conflicts, $mode);
        }
    }

    private function nullableId(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return is_numeric($value) ? (int) $value : null;
    }

    private function nullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
