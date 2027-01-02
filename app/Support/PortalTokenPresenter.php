<?php

namespace App\Support;

use App\Models\AccessToken;
use App\Models\Schedule;
use App\Models\Unit;
use App\Services\Portal\PortalTokenService;
use Carbon\CarbonImmutable;

final class PortalTokenPresenter
{
    /**
     * @return array{id: int, created_at: string|null, expires_at: string|null, last_accessed_at: string|null}
     */
    public static function present(AccessToken $token): array
    {
        return [
            'id' => (int) $token->id,
            'created_at' => self::utcIso($token->created_at),
            'expires_at' => self::utcIso($token->expires_at),
            'last_accessed_at' => self::utcIso($token->last_accessed_at),
        ];
    }

    /**
     * @return list<array{id: int, created_at: string|null, expires_at: string|null, last_accessed_at: string|null}>
     */
    public static function activeFor(Unit|Schedule $subject): array
    {
        return app(PortalTokenService::class)
            ->activeFor($subject)
            ->map(static fn (AccessToken $token): array => self::present($token))
            ->values()
            ->all();
    }

    /**
     * @param  list<int>  $scheduleIds
     * @return array<int, list<array{id: int, created_at: string|null, expires_at: string|null, last_accessed_at: string|null}>>
     */
    public static function activeForSchedules(array $scheduleIds): array
    {
        $map = [];

        foreach ($scheduleIds as $id) {
            $map[(int) $id] = [];
        }

        if ($scheduleIds === []) {
            return $map;
        }

        $tokens = AccessToken::query()
            ->whereIn('schedule_id', $scheduleIds)
            ->whereNull('revoked_at')
            ->where('expires_at', '>', CarbonImmutable::now('UTC'))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        foreach ($tokens as $token) {
            $map[(int) $token->schedule_id][] = self::present($token);
        }

        return $map;
    }

    private static function utcIso(?object $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return CarbonImmutable::instance($value)->setTimezone('UTC')->toIso8601String();
    }
}
