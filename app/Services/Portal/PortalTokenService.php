<?php

namespace App\Services\Portal;

use App\Models\AccessToken;
use App\Models\Schedule;
use App\Models\Unit;
use App\Services\Audit\AuditLogger;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class PortalTokenService
{
    private const DEFAULT_TTL_DAYS = 30;

    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array{plain_token: string, token: AccessToken}
     */
    public function issueForUnit(Unit|int $unit, string $actor, ?CarbonInterface $expiresAt = null): array
    {
        $subject = $unit instanceof Unit ? $unit : Unit::query()->findOrFail($unit);

        return $this->issue($subject, 'unit', $actor, $expiresAt);
    }

    /**
     * @return array{plain_token: string, token: AccessToken}
     */
    public function issueForSchedule(Schedule|int $schedule, string $actor, ?CarbonInterface $expiresAt = null): array
    {
        $subject = $schedule instanceof Schedule ? $schedule : Schedule::query()->findOrFail($schedule);

        return $this->issue($subject, 'schedule', $actor, $expiresAt);
    }

    public function revoke(AccessToken|int $token, string $actor): AccessToken
    {
        if (trim($actor) === '') {
            throw new InvalidArgumentException('Aktor wajib diisi.');
        }

        $id = $token instanceof AccessToken ? (int) $token->getKey() : $token;

        return DB::transaction(function () use ($id, $actor): AccessToken {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");
            $locked = AccessToken::query()->whereKey($id)->lockForUpdate()->firstOrFail();

            if ($locked->revoked_at !== null) {
                return $locked;
            }

            $now = CarbonImmutable::now('UTC');
            $locked->forceFill(['revoked_at' => $now])->save();
            $subject = $this->subjectInfo($locked);

            $this->audit->log($actor, 'portal_token_revoked', [
                'id' => (int) $locked->id,
                'subject_type' => $subject['type'],
                'subject_id' => $subject['id'],
                'expires_at' => $locked->expires_at?->copy()->setTimezone('UTC')->toIso8601String(),
                'revoked_at' => $now->toIso8601String(),
            ], 'access_token', (int) $locked->id);

            return $locked->refresh();
        });
    }

    public function resolve(string $plain): ?AccessToken
    {
        if (! preg_match('/^[A-Za-z0-9_-]{43}$/', $plain)) {
            return null;
        }

        $now = CarbonImmutable::now('UTC');
        $token = AccessToken::query()
            ->where('token_hash', hash('sha256', $plain))
            ->first();

        if (! $token instanceof AccessToken) {
            return null;
        }

        if ($token->revoked_at !== null) {
            return null;
        }

        if ($token->expires_at === null || $token->expires_at->lessThanOrEqualTo($now)) {
            return null;
        }

        if ($token->unit_id !== null) {
            if (! Unit::query()->whereKey($token->unit_id)->exists()) {
                return null;
            }
        } elseif ($token->schedule_id !== null) {
            if (! Schedule::query()->whereKey($token->schedule_id)->exists()) {
                return null;
            }
        } else {
            return null;
        }

        AccessToken::query()
            ->whereKey($token->getKey())
            ->update(['last_accessed_at' => $now]);
        $token->setAttribute('last_accessed_at', $now);

        return $token;
    }

    /**
     * @return Collection<int, AccessToken>
     */
    public function activeFor(Unit|Schedule $subject): Collection
    {
        $now = CarbonImmutable::now('UTC');
        $query = AccessToken::query()
            ->whereNull('revoked_at')
            ->where('expires_at', '>', $now);

        if ($subject instanceof Unit) {
            $query->where('unit_id', $subject->getKey());
        } else {
            $query->where('schedule_id', $subject->getKey());
        }

        return $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * @return array{plain_token: string, token: AccessToken}
     */
    private function issue(
        Unit|Schedule $subject,
        string $subjectType,
        string $actor,
        ?CarbonInterface $expiresAt,
    ): array {
        if (trim($actor) === '') {
            throw new InvalidArgumentException('Aktor wajib diisi.');
        }

        $now = CarbonImmutable::now('UTC');
        $expires = $expiresAt === null
            ? $now->addDays(self::DEFAULT_TTL_DAYS)
            : CarbonImmutable::instance($expiresAt)->setTimezone('UTC');

        if ($expires->lessThanOrEqualTo($now)) {
            throw new InvalidArgumentException('Masa berlaku tautan harus di masa depan.');
        }

        if ($expires->greaterThan($now->addYear())) {
            throw new InvalidArgumentException('Masa berlaku tautan maksimal 1 tahun.');
        }

        $plain = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $hash = hash('sha256', $plain);

        return DB::transaction(function () use ($subject, $subjectType, $actor, $expires, $now, $plain, $hash): array {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");

            $token = AccessToken::query()->create([
                'token_hash' => $hash,
                'unit_id' => $subjectType === 'unit' ? (int) $subject->getKey() : null,
                'schedule_id' => $subjectType === 'schedule' ? (int) $subject->getKey() : null,
                'expires_at' => $expires,
                'revoked_at' => null,
                'created_at' => $now,
                'last_accessed_at' => null,
            ]);

            $this->audit->log($actor, 'portal_token_issued', [
                'id' => (int) $token->id,
                'subject_type' => $subjectType,
                'subject_id' => (int) $subject->getKey(),
                'expires_at' => $expires->toIso8601String(),
            ], 'access_token', (int) $token->id);

            return [
                'plain_token' => $plain,
                'token' => $token,
            ];
        });
    }

    /**
     * @return array{type: string, id: int}
     */
    private function subjectInfo(AccessToken $token): array
    {
        if ($token->unit_id !== null) {
            return ['type' => 'unit', 'id' => (int) $token->unit_id];
        }

        if ($token->schedule_id !== null) {
            return ['type' => 'schedule', 'id' => (int) $token->schedule_id];
        }

        return ['type' => 'unknown', 'id' => 0];
    }
}
