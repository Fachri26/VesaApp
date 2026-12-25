<?php

namespace App\Services\Privacy;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class RetentionPruner
{
    private const CHUNK_SIZE = 500;

    /**
     * @return array<string, int>
     */
    public function prune(?CarbonImmutable $now = null): array
    {
        $now = ($now ?? CarbonImmutable::now('UTC'))->setTimezone('UTC');

        $rawDays = max(0, (int) config('vesa.retention.raw_message_days', 7));
        $failedDays = max(0, (int) config('vesa.retention.failed_message_max_days', 30));
        $maskedDays = max(0, (int) config('vesa.retention.masked_text_days', 14));
        $parseMonths = max(0, (int) config('vesa.retention.parse_results_months', 12));

        $rawCutoff = $now->subDays($rawDays);
        $failedCutoff = $now->subDays($failedDays);
        $maskedCutoff = $now->subDays($maskedDays);
        $parseCutoff = $now->subMonths($parseMonths);

        $counts = [
            'raw_text_selesai' => $this->clearReviewedMessages($rawCutoff),
            'raw_text_dilewati' => $this->clearIgnoredMessages(),
            'gagal_kedaluwarsa' => $this->expireFailedMessages($failedCutoff),
            'masked_text' => $this->clearMaskedText($maskedCutoff),
            'parse_results_deleted' => $this->deleteOldParseResults($parseCutoff),
            'unregistered_deleted' => $this->deleteExpiredUnregisteredLogs($now),
        ];

        Log::info('retention:prune selesai', $counts);

        return $counts;
    }

    private function clearReviewedMessages(CarbonImmutable $cutoff): int
    {
        $query = DB::table('pesan_masuk')
            ->where('status', 'selesai')
            ->whereNotNull('processed_at')
            ->where('processed_at', '<=', $cutoff)
            ->where(function (Builder $builder): void {
                $builder->whereNotNull('raw_text')->orWhereNotNull('callback_data');
            });

        return $this->updateChunked($query, [
            'raw_text' => null,
            'callback_data' => null,
        ]);
    }

    private function clearIgnoredMessages(): int
    {
        $query = DB::table('pesan_masuk')
            ->where('status', 'dilewati')
            ->where(function (Builder $builder): void {
                $builder->whereNotNull('raw_text')->orWhereNotNull('callback_data');
            });

        return $this->updateChunked($query, [
            'raw_text' => null,
            'callback_data' => null,
        ]);
    }

    private function expireFailedMessages(CarbonImmutable $cutoff): int
    {
        $query = DB::table('pesan_masuk')
            ->where('status', 'gagal')
            ->where('received_at', '<=', $cutoff)
            ->where(function (Builder $builder): void {
                $builder->whereNotNull('raw_text')
                    ->orWhereNotNull('callback_data')
                    ->orWhereNull('last_error')
                    ->orWhere('last_error', '!=', 'kedaluwarsa_retensi');
            });

        return $this->updateChunked($query, [
            'raw_text' => null,
            'callback_data' => null,
            'last_error' => 'kedaluwarsa_retensi',
        ]);
    }

    private function clearMaskedText(CarbonImmutable $cutoff): int
    {
        $query = DB::table('parse_results')
            ->whereNotNull('masked_text')
            ->where('created_at', '<=', $cutoff);

        return $this->updateChunked($query, ['masked_text' => null]);
    }

    private function deleteOldParseResults(CarbonImmutable $cutoff): int
    {
        $deleted = 0;

        DB::table('parse_results')
            ->where('created_at', '<=', $cutoff)
            ->chunkById(self::CHUNK_SIZE, function ($rows) use (&$deleted): void {
                $ids = $rows->pluck('id')->all();

                if ($ids !== []) {
                    $deleted += DB::table('parse_results')->whereIn('id', $ids)->delete();
                }
            });

        return $deleted;
    }

    private function deleteExpiredUnregisteredLogs(CarbonImmutable $now): int
    {
        $deleted = 0;

        DB::table('unregistered_sender_logs')
            ->where('expires_at', '<', $now)
            ->chunkById(self::CHUNK_SIZE, function ($rows) use (&$deleted): void {
                $ids = $rows->pluck('id')->all();

                if ($ids !== []) {
                    $deleted += DB::table('unregistered_sender_logs')->whereIn('id', $ids)->delete();
                }
            });

        return $deleted;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function updateChunked(Builder $query, array $values): int
    {
        $affected = 0;
        $table = $query->from;

        $query->chunkById(self::CHUNK_SIZE, function ($rows) use (&$affected, $values, $table): void {
            $ids = $rows->pluck('id')->all();

            if ($ids !== []) {
                $affected += DB::table($table)->whereIn('id', $ids)->update($values);
            }
        });

        return $affected;
    }
}
