<?php

namespace App\Services\Audit;

use Illuminate\Support\Facades\DB;

class AuditLogger
{
    /**
     * @var list<string>
     */
    private const REDACTED_KEYS = [
        'password',
        'remember_token',
        'token',
        'secret',
        'api_key',
        'raw_text',
        'masked_text',
        'snapshots',
    ];

    /**
     * @param  array<string, mixed>  $changes
     */
    public function log(
        string $actor,
        string $action,
        array $changes,
        ?string $entryType = null,
        ?int $entryId = null,
    ): void {
        DB::table('audit_logs')->insert([
            'actor' => $actor,
            'action' => $action,
            'changes' => json_encode($this->sanitize($changes), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'entry_type' => $entryType,
            'entry_id' => $entryId,
            'created_at' => now('UTC'),
        ]);
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    public function sanitize(array $changes): array
    {
        $clean = [];

        foreach ($changes as $key => $value) {
            if (is_string($key) && $this->isSecretKey($key)) {
                $clean[$key] = '[REDACTED]';

                continue;
            }

            if (is_array($value)) {
                $clean[$key] = $this->sanitize($value);

                continue;
            }

            if (is_object($value)) {
                $clean[$key] = $this->sanitize(json_decode(
                    json_encode($value, JSON_THROW_ON_ERROR),
                    true,
                    512,
                    JSON_THROW_ON_ERROR
                ));

                continue;
            }

            $clean[$key] = $value;
        }

        return $clean;
    }

    private function isSecretKey(string $key): bool
    {
        $normalized = strtolower($key);

        if (in_array($normalized, self::REDACTED_KEYS, true)) {
            return true;
        }

        foreach (self::REDACTED_KEYS as $secretKey) {
            if (str_contains($normalized, $secretKey)) {
                return true;
            }
        }

        return false;
    }
}
