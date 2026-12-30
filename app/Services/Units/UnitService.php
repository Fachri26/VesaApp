<?php

namespace App\Services\Units;

use App\Enums\UnitNoteChannel;
use App\Enums\UnitStatus;
use App\Models\Unit;
use App\Models\UnitStatusLog;
use App\Services\Audit\AuditLogger;
use App\Services\Audit\EntryWriter;
use App\Services\Audit\VersionMismatchException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class UnitService
{
    public function __construct(
        private readonly EntryWriter $writer,
        private readonly AuditLogger $audit,
        private readonly UnitChecklist $checklist,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(array $attributes, string $actor, string $source = 'admin'): Unit
    {
        if (empty($attributes['client_id'])) {
            throw new InvalidArgumentException('Klien unit wajib diisi.');
        }

        $checklist = array_key_exists('checklist', $attributes) && $attributes['checklist'] !== null
            ? $this->checklist->validate($attributes['checklist'])
            : UnitChecklist::default();

        $unit = new Unit([
            'client_id' => $attributes['client_id'],
            'schedule_id' => $attributes['schedule_id'] ?? null,
            'checklist' => $checklist,
            'status' => UnitStatus::Diterima,
            'collected_at' => null,
        ]);

        /** @var Unit $created */
        $created = $this->writer->create($unit, $actor, $source);

        return $created;
    }

    public function transition(
        Unit $unit,
        UnitStatus $target,
        int $expectedVersion,
        string $actor,
        string $source = 'admin',
        ?int $approvedAmount = null,
        ?UnitNoteChannel $channel = null,
        ?string $evidence = null,
    ): Unit {
        if ($approvedAmount !== null && $approvedAmount < 0) {
            throw new InvalidArgumentException('Nominal persetujuan tidak boleh negatif.');
        }

        if ($approvedAmount !== null && $channel === null) {
            throw new InvalidArgumentException('Saluran persetujuan wajib diisi bila nominal disetujui.');
        }

        return DB::transaction(function () use (
            $unit,
            $target,
            $expectedVersion,
            $actor,
            $source,
            $approvedAmount,
            $channel,
            $evidence,
        ): Unit {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");
            $locked = Unit::query()->whereKey($unit->getKey())->lockForUpdate()->first();

            if (! $locked instanceof Unit) {
                throw new VersionMismatchException('Entri tidak ditemukan.', null, null);
            }

            $currentVersion = (int) $locked->version;

            if ($currentVersion !== $expectedVersion) {
                throw new VersionMismatchException(
                    'Versi entri sudah berubah.',
                    $locked->attributesToArray(),
                    $currentVersion,
                );
            }

            $from = $locked->status;

            if (! $from instanceof UnitStatus || ! $from->canTransitionTo($target)) {
                throw new InvalidArgumentException(
                    'Transisi status unit tidak sah: '.($from?->value ?? '?').' -> '.$target->value.'.'
                );
            }

            $recordsApproval = $from === UnitStatus::MenungguPersetujuan && $target === UnitStatus::Dikerjakan;

            if (($approvedAmount !== null || $channel !== null) && ! $recordsApproval) {
                throw new InvalidArgumentException('Persetujuan hanya dicatat pada transisi menunggu_persetujuan ke dikerjakan.');
            }

            $changes = [
                'status' => $target,
                'collected_at' => $target === UnitStatus::Diambil ? now('UTC') : null,
            ];

            /** @var Unit $updated */
            $updated = $this->writer->update($locked, $expectedVersion, $changes, $actor, $source);

            UnitStatusLog::query()->create([
                'unit_id' => $updated->id,
                'status' => $target->value,
                'approved_amount' => $recordsApproval ? $approvedAmount : null,
                'channel' => $recordsApproval ? $channel?->value : null,
                'actor' => $actor,
                'created_at' => now('UTC'),
            ]);

            $auditChanges = [
                'from' => $from->value,
                'to' => $target->value,
            ];

            if ($recordsApproval) {
                $auditChanges['approved_amount'] = $approvedAmount;
                $auditChanges['channel'] = $channel?->value;
                $auditChanges['without_approval'] = $approvedAmount === null;
                $auditChanges['evidence'] = $evidence;
            }

            $this->audit->log($actor, 'unit_status_changed', $auditChanges, 'unit', $updated->id);

            return $updated;
        });
    }

    public function recordApproval(
        Unit $unit,
        int $amount,
        UnitNoteChannel $channel,
        string $actor,
        ?string $evidence = null,
    ): UnitStatusLog {
        if ($amount < 0) {
            throw new InvalidArgumentException('Nominal persetujuan tidak boleh negatif.');
        }

        return DB::transaction(function () use ($unit, $amount, $channel, $actor, $evidence): UnitStatusLog {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");
            $locked = Unit::query()->whereKey($unit->getKey())->lockForUpdate()->first();

            if (! $locked instanceof Unit) {
                throw new InvalidArgumentException('Unit tidak ditemukan.');
            }

            $status = $locked->status;
            $since = now('UTC')->subMinutes(5);

            $duplicate = UnitStatusLog::query()
                ->where('unit_id', $locked->id)
                ->where('status', $status->value)
                ->whereNotNull('approved_amount')
                ->where('created_at', '>=', $since)
                ->exists();

            if ($duplicate) {
                throw new InvalidArgumentException('Persetujuan untuk status ini sudah dicatat dalam 5 menit terakhir.');
            }

            $log = UnitStatusLog::query()->create([
                'unit_id' => $locked->id,
                'status' => $status->value,
                'approved_amount' => $amount,
                'channel' => $channel->value,
                'actor' => $actor,
                'created_at' => now('UTC'),
            ]);

            $this->audit->log($actor, 'unit_approval_recorded', [
                'status' => $status->value,
                'approved_amount' => $amount,
                'channel' => $channel->value,
                'evidence' => $evidence,
            ], 'unit', $locked->id);

            return $log;
        });
    }

    public function addChecklistItem(
        Unit $unit,
        string $bucket,
        string $item,
        int $expectedVersion,
        string $actor,
        string $source = 'admin',
    ): Unit {
        return DB::transaction(function () use ($unit, $bucket, $item, $expectedVersion, $actor, $source): Unit {
            $locked = Unit::query()->whereKey($unit->getKey())->lockForUpdate()->first();

            if (! $locked instanceof Unit) {
                throw new VersionMismatchException('Entri tidak ditemukan.', null, null);
            }

            $checklist = $this->checklist->addItem($locked->checklist, $bucket, $item);

            /** @var Unit $updated */
            $updated = $this->writer->update($locked, $expectedVersion, ['checklist' => $checklist], $actor, $source);

            return $updated;
        });
    }

    /**
     * @param  array<string, mixed>  $checklist
     */
    public function updateChecklist(
        Unit $unit,
        array $checklist,
        int $expectedVersion,
        string $actor,
        string $source = 'admin',
    ): Unit {
        $validated = $this->checklist->validate($checklist);

        /** @var Unit $updated */
        $updated = $this->writer->update($unit, $expectedVersion, ['checklist' => $validated], $actor, $source);

        return $updated;
    }
}
