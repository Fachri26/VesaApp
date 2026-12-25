<?php

namespace App\Services\Bot;

use App\Models\IncomingMessage;
use App\Models\Schedule;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class EntryResolver
{
    public function findByCode(string $code, bool $withTrashed = true): ?Schedule
    {
        $normalized = strtoupper(trim($code));

        if (preg_match('/^J-\d+$/', $normalized) !== 1) {
            return null;
        }

        $query = Schedule::query()->with('client')->whereRaw('upper(code) = ?', [$normalized]);

        if ($withTrashed) {
            $query->withTrashed();
        }

        return $query->first();
    }

    public function findById(int $id, bool $withTrashed = true): ?Schedule
    {
        $query = Schedule::query()->with('client')->whereKey($id);

        if ($withTrashed) {
            $query->withTrashed();
        }

        return $query->first();
    }

    /**
     * @return list<string>
     */
    public function codesFromReply(IncomingMessage $message): array
    {
        if ($message->reply_to_message_id === null || $message->chat_id === null) {
            return [];
        }

        $row = DB::table('outbound_messages')
            ->where('chat_id', $message->chat_id)
            ->where('telegram_message_id', $message->reply_to_message_id)
            ->orderByDesc('id')
            ->first();

        if ($row === null) {
            return [];
        }

        $payload = json_decode((string) $row->payload, true);

        if (! is_array($payload) || ! is_string($payload['text'] ?? null)) {
            return [];
        }

        return self::extractCodes($payload['text']);
    }

    /**
     * @return list<string>
     */
    public static function extractCodes(string $text): array
    {
        if (preg_match_all('/\bJ-\d+\b/i', $text, $matches) !== false && $matches[0] !== []) {
            return array_values(array_unique(array_map('strtoupper', $matches[0])));
        }

        return [];
    }

    /**
     * @return array{status: string, schedule: ?Schedule, schedules: list<Schedule>}
     */
    public function resolveTarget(IncomingMessage $message, ?string $explicitCode = null): array
    {
        if ($explicitCode !== null && trim($explicitCode) !== '') {
            $schedule = $this->findByCode($explicitCode, true);

            if (! $schedule instanceof Schedule) {
                return ['status' => 'not_found', 'schedule' => null, 'schedules' => []];
            }

            return ['status' => 'found', 'schedule' => $schedule, 'schedules' => [$schedule]];
        }

        if ($message->reply_to_message_id !== null) {
            $codes = $this->codesFromReply($message);

            if ($codes === []) {
                return ['status' => 'none', 'schedule' => null, 'schedules' => []];
            }

            $schedules = $this->schedulesForCodes($codes);

            if ($schedules === []) {
                return ['status' => 'not_found', 'schedule' => null, 'schedules' => []];
            }

            if (count($schedules) === 1) {
                return ['status' => 'found', 'schedule' => $schedules[0], 'schedules' => $schedules];
            }

            return ['status' => 'multiple', 'schedule' => null, 'schedules' => $schedules];
        }

        return ['status' => 'none', 'schedule' => null, 'schedules' => []];
    }

    /**
     * @param  list<Schedule>  $schedules
     * @return list<list<array{text: string, callback_data: string}>>
     */
    public function choiceButtons(array $schedules, string $action, bool $withOther = true): array
    {
        $rows = [];

        foreach (array_slice($schedules, 0, 3) as $schedule) {
            $rows[] = [[
                'text' => ScheduleText::summary($schedule),
                'callback_data' => "j:{$schedule->id}:{$action}:{$schedule->version}",
            ]];
        }

        if ($withOther) {
            $rows[] = [[
                'text' => 'Lainnya',
                'callback_data' => 'j:0:lainnya:0',
            ]];
        }

        return $rows;
    }

    /**
     * @return Collection<int, Schedule>
     */
    public function latestEditable(int $limit = 3): Collection
    {
        return Schedule::query()
            ->with('client')
            ->whereNotIn('status', ['dibatalkan', 'selesai'])
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    /**
     * @param  list<string>  $codes
     * @return list<Schedule>
     */
    public function schedulesForCodes(array $codes): array
    {
        $schedules = [];

        foreach ($codes as $code) {
            $schedule = $this->findByCode($code, true);

            if ($schedule instanceof Schedule) {
                $schedules[] = $schedule;
            }
        }

        return $schedules;
    }
}
