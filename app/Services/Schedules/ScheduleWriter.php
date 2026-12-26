<?php

namespace App\Services\Schedules;

use App\Models\Client;
use App\Models\Schedule;
use App\Services\Audit\EntryWriter;
use App\Services\Parser\Decision\EntryDraft;
use App\Services\Settings\Settings;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class ScheduleWriter
{
    /**
     * @var list<string>
     */
    private const ALLOWED_STATUSES = ['terjadwal', 'tentatif', 'menunggu_konfirmasi', 'belum_sepakat'];

    /**
     * @var list<string>
     */
    private const JOB_TYPES = ['laptop_komputer', 'cctv', 'listrik_jaringan', 'lainnya'];

    public function __construct(
        private readonly EntryWriter $entries,
        private readonly EntryCodeGenerator $codes,
        private readonly ConflictDetector $detector,
    ) {}

    public function createFromBot(
        EntryDraft $draft,
        string $status,
        string $source,
        ?int $parseResultId,
        ?string $actor = null,
        bool $confirmOverlap = false,
    ): Schedule {
        if (! in_array($status, self::ALLOWED_STATUSES, true)) {
            throw new InvalidArgumentException("Status jadwal bot tidak dikenal: {$status}.");
        }

        $data = $draft->toArray();

        return DB::transaction(function () use ($data, $status, $source, $parseResultId, $actor, $confirmOverlap): Schedule {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");

            if ($parseResultId !== null) {
                DB::selectOne(
                    'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))',
                    ['schedule_parse:'.$parseResultId],
                );

                $existing = Schedule::withTrashed()
                    ->where('parse_result_id', $parseResultId)
                    ->first();

                if ($existing instanceof Schedule) {
                    return $existing;
                }
            }

            $clientId = (int) ($data['client_id'] ?? 0);

            if ($clientId <= 0) {
                throw new InvalidArgumentException('Jadwal dari bot wajib memiliki client_id.');
            }

            $client = Client::query()->findOrFail($clientId);
            $jobType = is_string($data['job_type'] ?? null) ? $data['job_type'] : 'lainnya';

            if (! in_array($jobType, self::JOB_TYPES, true)) {
                throw new InvalidArgumentException("Jenis pekerjaan tidak dikenal: {$jobType}.");
            }

            $startsAt = $this->toUtc($data['starts_at'] ?? null);
            $windowEnd = $this->toUtc($data['window_end'] ?? null);

            if ($status === 'belum_sepakat') {
                $startsAt = null;
                $windowEnd = null;
            } elseif ($startsAt === null) {
                throw new InvalidArgumentException('Jadwal dengan status ini wajib memiliki starts_at.');
            }

            $tentative = $status === 'tentatif' || (bool) ($data['tentative'] ?? false);

            if ($status === 'belum_sepakat') {
                $timeExact = false;
            } elseif ($status === 'tentatif') {
                $timeExact = false;
            } elseif ($status === 'menunggu_konfirmasi') {
                $timeExact = ! $tentative && (bool) ($data['time_exact'] ?? true);
            } else {
                $timeExact = ! $tentative && (bool) ($data['time_exact'] ?? true);
            }

            if (! $tentative) {
                $windowEnd = null;
            }

            $location = $data['location'] ?? null;

            if (! is_string($location) || trim($location) === '') {
                $location = $client->address;
            }

            $duration = (int) ($data['duration_min'] ?? 0);

            if ($duration <= 0) {
                $duration = max(1, (int) Settings::get('schedule.duration_default_min'));
            }

            $telegramId = $data['telegram_id'] ?? null;
            $resolvedActor = $actor ?? (is_scalar($telegramId) ? (string) $telegramId : 'bot');

            $schedule = new Schedule([
                'code' => $this->codes->next('J'),
                'client_id' => $client->id,
                'contact_id' => isset($data['contact_id']) && is_numeric($data['contact_id'])
                    ? (int) $data['contact_id']
                    : null,
                'parse_result_id' => $parseResultId,
                'job_type' => $jobType,
                'starts_at' => $startsAt?->format('Y-m-d H:i:sP'),
                'window_end' => $windowEnd?->format('Y-m-d H:i:sP'),
                'duration_min' => $duration,
                'time_exact' => $timeExact,
                'location' => $location,
                'problem' => is_string($data['problem'] ?? null) ? $data['problem'] : null,
                'status' => $status,
                'completed_on' => null,
                'version' => 1,
                'reminder_enabled' => ! in_array($status, ['menunggu_konfirmasi', 'belum_sepakat'], true),
            ]);

            $conflictMode = (string) Settings::get('conflict.K4');

            // Entri sistem (kedaluwarsa/dipindahkan) tetap disimpan sebagai menunggu_konfirmasi
            // agar tidak hilang; K4 B/C hanya menahan konfirmasi bot yang interaktif.
            if ($source === 'bot' && ! $confirmOverlap && in_array($conflictMode, ['B', 'C'], true)) {
                $interval = $this->detector->intervalFor($schedule);

                if ($interval !== null) {
                    $conflicts = $this->detector->conflictsForInterval($interval);

                    if ($conflicts->isNotEmpty()) {
                        throw new ScheduleConflictException($conflicts, $conflictMode);
                    }
                }
            }

            $created = $this->entries->create($schedule, $resolvedActor, $source, $parseResultId);

            /** @var Schedule $created */
            return $created;
        });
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
            throw new InvalidArgumentException('Nilai waktu jadwal tidak valid.');
        }

        return CarbonImmutable::parse($value, 'UTC')->setTimezone('UTC');
    }
}
