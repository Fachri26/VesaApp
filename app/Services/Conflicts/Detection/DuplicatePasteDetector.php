<?php

namespace App\Services\Conflicts\Detection;

use App\Models\IncomingMessage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class DuplicatePasteDetector
{
    public function detect(IncomingMessage $message): ?DuplicatePasteMatch
    {
        $hash = $message->content_hash;

        if (! is_string($hash) || $hash === '') {
            return null;
        }

        $receivedAt = $message->received_at !== null
            ? CarbonImmutable::instance($message->received_at)->setTimezone('UTC')
            : CarbonImmutable::now('UTC');

        $query = DB::table('pesan_masuk')
            ->where('content_hash', $hash)
            ->where('id', '<>', $message->id)
            ->where('update_id', '<>', $message->update_id)
            ->where('received_at', '>=', $receivedAt->subHours(24)->format('Y-m-d H:i:sP'))
            ->where('received_at', '<=', $receivedAt->format('Y-m-d H:i:sP'));

        if ($message->message_id !== null) {
            $query->where(function ($builder) use ($message): void {
                $builder->whereNull('message_id')
                    ->orWhere('message_id', '<>', $message->message_id);
            });
        }

        $candidate = $query
            ->orderByDesc('received_at')
            ->orderByDesc('id')
            ->first();

        if ($candidate === null) {
            return null;
        }

        $parseIds = DB::table('parse_results')
            ->where('message_id', $candidate->id)
            ->orderByDesc('id')
            ->pluck('id');

        foreach ($parseIds as $parseId) {
            $schedule = DB::table('schedules')
                ->where('parse_result_id', $parseId)
                ->orderByDesc('id')
                ->first(['id', 'code']);

            if ($schedule !== null) {
                return new DuplicatePasteMatch(
                    (int) $candidate->id,
                    (int) $candidate->update_id,
                    'schedule',
                    (int) $schedule->id,
                    (string) $schedule->code,
                );
            }

            $expense = DB::table('expenses')
                ->where('parse_result_id', $parseId)
                ->orderByDesc('id')
                ->first(['id', 'code']);

            if ($expense !== null) {
                return new DuplicatePasteMatch(
                    (int) $candidate->id,
                    (int) $candidate->update_id,
                    'expense',
                    (int) $expense->id,
                    (string) $expense->code,
                );
            }
        }

        return new DuplicatePasteMatch(
            (int) $candidate->id,
            (int) $candidate->update_id,
        );
    }
}
