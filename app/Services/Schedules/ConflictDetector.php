<?php

namespace App\Services\Schedules;

use App\Models\Schedule;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Collection;

final class ConflictDetector
{
    /**
     * @var list<string>
     */
    private const IGNORED_STATUSES = ['dibatalkan', 'belum_sepakat'];

    /**
     * Interval setengah terbuka [mulai, akhir) untuk sebuah jadwal.
     * Jadwal dibatalkan, soft-deleted, atau belum sepakat tidak memiliki interval.
     *
     * @return array{start: CarbonImmutable, end: CarbonImmutable}|null
     */
    public function intervalFor(Schedule $schedule): ?array
    {
        if ($schedule->trashed()) {
            return null;
        }

        $status = $schedule->status?->value ?? (string) $schedule->status;

        if (in_array($status, self::IGNORED_STATUSES, true)) {
            return null;
        }

        if ($schedule->starts_at === null) {
            return null;
        }

        $start = CarbonImmutable::instance($schedule->starts_at)->setTimezone('UTC');
        $usesWindow = in_array($status, ['tentatif', 'menunggu_konfirmasi'], true);

        if ($usesWindow && $schedule->window_end !== null) {
            $end = CarbonImmutable::instance($schedule->window_end)->setTimezone('UTC');
        } else {
            $end = $start->addMinutes(max(1, (int) $schedule->duration_min));
        }

        if ($end->lessThanOrEqualTo($start)) {
            $end = $start->addMinutes(max(1, (int) $schedule->duration_min));
        }

        return ['start' => $start, 'end' => $end];
    }

    /**
     * Bentrok bila mulaiA < akhirB && mulaiB < akhirA (interval setengah terbuka).
     *
     * @param  array<string, mixed>|array{0: mixed, 1: mixed}  $intervalB
     */
    public function overlaps(Schedule $a, array $intervalB): bool
    {
        $intervalA = $this->intervalFor($a);

        if ($intervalA === null) {
            return false;
        }

        $other = $this->normalizeInterval($intervalB);

        if ($other === null) {
            return false;
        }

        return $intervalA['start']->lessThan($other['end'])
            && $other['start']->lessThan($intervalA['end']);
    }

    /**
     * @param  array{start: CarbonImmutable, end: CarbonImmutable}  $interval
     * @return Collection<int, Schedule>
     */
    public function conflictsForInterval(array $interval, ?int $excludeId = null): Collection
    {
        $query = Schedule::query()
            ->with('client:id,name')
            ->whereNull('deleted_at')
            ->whereNotIn('status', self::IGNORED_STATUSES)
            ->whereNotNull('starts_at')
            ->orderBy('starts_at')
            ->orderBy('id');

        if ($excludeId !== null) {
            $query->whereKeyNot($excludeId);
        }

        return $query->get()->filter(function (Schedule $candidate) use ($interval): bool {
            $candidateInterval = $this->intervalFor($candidate);

            if ($candidateInterval === null) {
                return false;
            }

            return $interval['start']->lessThan($candidateInterval['end'])
                && $candidateInterval['start']->lessThan($interval['end']);
        })->values();
    }

    /**
     * @return Collection<int, Schedule>
     */
    public function conflictsFor(Schedule $schedule): Collection
    {
        $interval = $this->intervalFor($schedule);

        if ($interval === null) {
            return collect();
        }

        return $this->conflictsForInterval($interval, (int) $schedule->id);
    }

    /**
     * @param  Collection<int, Schedule>  $schedules
     * @return array<int, list<int>>
     */
    public function conflictMap(Collection $schedules): array
    {
        $map = [];

        foreach ($schedules as $schedule) {
            $map[(int) $schedule->id] = [];
        }

        $items = $schedules->values();

        for ($i = 0; $i < $items->count(); $i++) {
            $a = $items[$i];
            $intervalA = $this->intervalFor($a);

            if ($intervalA === null) {
                continue;
            }

            for ($j = $i + 1; $j < $items->count(); $j++) {
                $b = $items[$j];
                $intervalB = $this->intervalFor($b);

                if ($intervalB === null) {
                    continue;
                }

                if ($intervalA['start']->lessThan($intervalB['end'])
                    && $intervalB['start']->lessThan($intervalA['end'])) {
                    $map[(int) $a->id][] = (int) $b->id;
                    $map[(int) $b->id][] = (int) $a->id;
                }
            }
        }

        return $map;
    }

    /**
     * @param  array<string, mixed>|array{0: mixed, 1: mixed}  $interval
     * @return array{start: CarbonImmutable, end: CarbonImmutable}|null
     */
    private function normalizeInterval(array $interval): ?array
    {
        $start = $interval['start'] ?? $interval['starts_at'] ?? $interval[0] ?? null;
        $end = $interval['end'] ?? $interval['ends_at'] ?? $interval['window_end'] ?? $interval[1] ?? null;

        $startAt = $this->toUtc($start);
        $endAt = $this->toUtc($end);

        if ($startAt === null || $endAt === null || $endAt->lessThanOrEqualTo($startAt)) {
            return null;
        }

        return ['start' => $startAt, 'end' => $endAt];
    }

    private function toUtc(mixed $value): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->setTimezone('UTC');
        }

        if (! is_string($value)) {
            return null;
        }

        return CarbonImmutable::parse($value, 'UTC')->setTimezone('UTC');
    }
}
