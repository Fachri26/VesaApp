<?php

namespace App\Services\Settings;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

class SettingsRepository
{
    /**
     * @return array<string, array<string, mixed>>
     */
    public static function definitions(): array
    {
        $definitions = [
            'bot.max_questions' => ['type' => 'integer', 'default' => 3, 'min' => 1, 'max' => 3],
            'confirm.expire_hours' => ['type' => 'integer', 'default' => 12, 'min' => 1, 'max' => 72],
            'message.long_threshold' => ['type' => 'integer', 'default' => 3900, 'min' => 500, 'max' => 4096],
            'nominal.confirm_below' => ['type' => 'integer', 'default' => 100_000, 'min' => 0],
            'nominal.confirm_above' => ['type' => 'integer', 'default' => 1_000_000, 'min' => 0],
            'reminder.morning_time' => ['type' => 'time', 'default' => '07:00'],
            'reminder.morning_enabled' => ['type' => 'boolean', 'default' => true],
            'reminder.morning_empty_message' => ['type' => 'boolean', 'default' => false],
            'reminder.catchup_window_hours' => ['type' => 'integer', 'default' => 3, 'min' => 0, 'max' => 12],
            'parser.technician_names' => ['type' => 'array', 'default' => []],
            'invoice.due_days' => ['type' => 'integer', 'default' => 7, 'min' => 0, 'max' => 365],
            'schedule.duration_default_min' => ['type' => 'integer', 'default' => 60, 'min' => 1, 'max' => 1440],
            'schedule.windows' => [
                'type' => 'array',
                'default' => [
                    'pagi' => ['07:00', '11:00'],
                    'siang' => ['11:00', '15:00'],
                    'sore' => ['15:00', '18:00'],
                    'malam' => ['18:00', '21:00'],
                ],
            ],
            'schedule.visit_hours' => [
                'type' => 'array',
                'default' => ['07:00', '21:00'],
            ],
            'prayer.offsets_min' => [
                'type' => 'array',
                'default' => [
                    'sebelum' => -30,
                    'setelah' => 30,
                    'habis' => 30,
                    'sekitar' => 0,
                ],
            ],
        ];

        foreach (range(1, 9) as $number) {
            $definitions["conflict.K{$number}"] = [
                'type' => 'enum',
                'default' => 'A',
                'values' => $number === 2 ? ['A', 'B', 'C', 'D'] : ['A', 'B', 'C'],
            ];
        }

        $definitions['conflict.K11'] = [
            'type' => 'enum',
            'default' => 'A',
            'values' => ['A', 'B'],
        ];

        $definitions['conflict.criteria.K1'] = [
            'type' => 'array',
            'default' => ['item_similarity' => 0.8],
        ];

        $definitions['conflict.criteria.K6'] = [
            'type' => 'array',
            'default' => ['window_days' => 1],
        ];

        return $definitions;
    }

    /**
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return array_map(
            static fn (array $definition): mixed => $definition['default'],
            self::definitions()
        );
    }

    public function get(string $key): mixed
    {
        $definition = $this->definition($key);

        $raw = DB::table('settings')->where('key', $key)->value('value');

        if ($raw === null) {
            return $definition['default'];
        }

        try {
            $value = json_decode((string) $raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException("Nilai setting tidak valid untuk kunci {$key}.", 0, $exception);
        }

        return $this->validate($key, $value, $definition);
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        $values = [];

        foreach (array_keys(self::definitions()) as $key) {
            $values[$key] = $this->get($key);
        }

        return $values;
    }

    public function set(string $key, mixed $value, string $actor = 'admin'): void
    {
        $this->setMany([$key => $value], $actor);
    }

    /**
     * Menyimpan beberapa kunci sekaligus. Semua kunci tervalidasi lebih dulu dan
     * perubahan yang benar-benar berubah dicatat dalam satu baris audit.
     *
     * @param  array<string, mixed>  $values
     */
    public function setMany(array $values, string $actor = 'admin'): void
    {
        if ($values === []) {
            return;
        }

        $definitions = self::definitions();
        $normalized = [];

        foreach ($values as $key => $value) {
            if (! is_string($key) || ! array_key_exists($key, $definitions)) {
                throw new InvalidArgumentException("Kunci setting tidak dikenal: {$key}.");
            }

            $normalized[$key] = $this->validate($key, $value, $definitions[$key]);
        }

        DB::transaction(function () use ($normalized, $actor, $definitions): void {
            $previous = [];

            foreach ($normalized as $key => $value) {
                $raw = DB::table('settings')->where('key', $key)->value('value');

                if ($raw === null) {
                    $previous[$key] = $definitions[$key]['default'];

                    continue;
                }

                try {
                    $previous[$key] = json_decode((string) $raw, true, 512, JSON_THROW_ON_ERROR);
                } catch (JsonException $exception) {
                    throw new InvalidArgumentException("Nilai setting tidak valid untuk kunci {$key}.", 0, $exception);
                }
            }

            $effective = array_merge($previous, $normalized);
            $this->assertCrossField($effective);

            $changes = [];

            foreach ($normalized as $key => $value) {
                if ($this->valuesEqual($previous[$key], $value)) {
                    continue;
                }

                DB::table('settings')->updateOrInsert(
                    ['key' => $key],
                    ['value' => json_encode($value, JSON_THROW_ON_ERROR)]
                );

                $changes[$key] = [
                    'from' => $previous[$key],
                    'to' => $value,
                ];
            }

            if ($changes === []) {
                return;
            }

            DB::table('audit_logs')->insert([
                'actor' => $actor,
                'action' => 'settings_updated',
                'changes' => json_encode($changes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'entry_type' => 'setting',
                'entry_id' => null,
                'created_at' => now('UTC'),
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $effective
     */
    private function assertCrossField(array $effective): void
    {
        if (! array_key_exists('nominal.confirm_below', $effective) || ! array_key_exists('nominal.confirm_above', $effective)) {
            return;
        }

        if ((int) $effective['nominal.confirm_below'] >= (int) $effective['nominal.confirm_above']) {
            throw new InvalidArgumentException('Ambang bawah harus lebih kecil dari ambang atas.');
        }
    }

    private function valuesEqual(mixed $previous, mixed $value): bool
    {
        if (is_array($previous) && is_array($value)) {
            return $previous == $value;
        }

        return $previous === $value;
    }

    public function seedDefaults(): void
    {
        foreach (self::defaults() as $key => $value) {
            DB::table('settings')->insertOrIgnore([
                'key' => $key,
                'value' => json_encode($value, JSON_THROW_ON_ERROR),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $definition
     * @return array<string, mixed>
     */
    private function definition(string $key): array
    {
        $definitions = self::definitions();

        if (! array_key_exists($key, $definitions)) {
            throw new InvalidArgumentException("Kunci setting tidak dikenal: {$key}.");
        }

        return $definitions[$key];
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private function validate(string $key, mixed $value, array $definition): mixed
    {
        return match ($definition['type']) {
            'integer' => $this->validateInteger($key, $value, $definition),
            'boolean' => is_bool($value)
                ? $value
                : throw new InvalidArgumentException("Setting {$key} harus berupa boolean."),
            'time' => $this->validateTime($key, $value),
            'enum' => $this->validateEnum($key, $value, $definition),
            'array' => $this->validateArray($key, $value),
            default => throw new InvalidArgumentException("Tipe setting tidak dikenal untuk kunci {$key}."),
        };
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private function validateInteger(string $key, mixed $value, array $definition): int
    {
        if (! is_int($value)) {
            throw new InvalidArgumentException("Setting {$key} harus berupa bilangan bulat.");
        }

        if (isset($definition['min']) && $value < $definition['min']) {
            throw new InvalidArgumentException("Setting {$key} minimal {$definition['min']}.");
        }

        if (isset($definition['max']) && $value > $definition['max']) {
            throw new InvalidArgumentException("Setting {$key} maksimal {$definition['max']}.");
        }

        return $value;
    }

    private function validateTime(string $key, mixed $value): string
    {
        if (! is_string($value) || ! preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $value)) {
            throw new InvalidArgumentException("Setting {$key} harus berformat HH:MM.");
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private function validateEnum(string $key, mixed $value, array $definition): string
    {
        if (! is_string($value) || ! in_array($value, $definition['values'], true)) {
            throw new InvalidArgumentException("Nilai setting {$key} tidak diizinkan.");
        }

        return $value;
    }

    private function validateArray(string $key, mixed $value): array
    {
        if (! is_array($value)) {
            throw new InvalidArgumentException("Setting {$key} harus berupa array.");
        }

        return match ($key) {
            'schedule.windows' => $this->validateScheduleWindows($value),
            'schedule.visit_hours' => $this->validateVisitHours($value),
            'prayer.offsets_min' => $this->validatePrayerOffsets($value),
            'parser.technician_names' => $this->validateTechnicianNames($value),
            'conflict.criteria.K1' => $this->validateK1Criteria($value),
            'conflict.criteria.K6' => $this->validateK6Criteria($value),
            default => $value,
        };
    }

    /**
     * @param  array<mixed>  $value
     * @return array{item_similarity: float}
     */
    private function validateK1Criteria(array $value): array
    {
        if (! array_key_exists('item_similarity', $value)) {
            throw new InvalidArgumentException('Setting conflict.criteria.K1 wajib memuat item_similarity.');
        }

        $similarity = $value['item_similarity'];

        if (! is_int($similarity) && ! is_float($similarity)) {
            throw new InvalidArgumentException('Setting conflict.criteria.K1.item_similarity harus berupa angka.');
        }

        if ($similarity < 0 || $similarity > 1) {
            throw new InvalidArgumentException('Setting conflict.criteria.K1.item_similarity harus antara 0 dan 1.');
        }

        return ['item_similarity' => (float) $similarity];
    }

    /**
     * @param  array<mixed>  $value
     * @return array{window_days: int}
     */
    private function validateK6Criteria(array $value): array
    {
        if (! array_key_exists('window_days', $value)) {
            throw new InvalidArgumentException('Setting conflict.criteria.K6 wajib memuat window_days.');
        }

        $days = $value['window_days'];

        if (! is_int($days)) {
            throw new InvalidArgumentException('Setting conflict.criteria.K6.window_days harus berupa bilangan bulat.');
        }

        if ($days < 0 || $days > 365) {
            throw new InvalidArgumentException('Setting conflict.criteria.K6.window_days harus antara 0 dan 365.');
        }

        return ['window_days' => $days];
    }

    /**
     * @param  array<mixed>  $value
     * @return list<string>
     */
    private function validateTechnicianNames(array $value): array
    {
        if (! array_is_list($value)) {
            throw new InvalidArgumentException('Setting parser.technician_names harus berupa daftar nama.');
        }

        $names = [];
        $seen = [];

        foreach ($value as $item) {
            if (! is_string($item)) {
                throw new InvalidArgumentException('Nama teknisi harus berupa teks.');
            }

            $trimmed = trim($item);

            if ($trimmed === '') {
                continue;
            }

            if (mb_strlen($trimmed) > 100) {
                throw new InvalidArgumentException('Nama teknisi maksimal 100 karakter.');
            }

            $normalized = mb_strtolower($trimmed);

            if (isset($seen[$normalized])) {
                continue;
            }

            $seen[$normalized] = true;
            $names[] = $trimmed;
        }

        return $names;
    }

    private function validateScheduleWindows(array $value): array
    {
        $expected = ['pagi', 'siang', 'sore', 'malam'];

        if (! $this->hasExactKeys($value, $expected)) {
            throw new InvalidArgumentException('Setting schedule.windows harus memuat pagi, siang, sore, malam.');
        }

        $normalized = [];

        foreach ($expected as $window) {
            $normalized[$window] = $this->validateTimeRange("schedule.windows.{$window}", $value[$window]);
        }

        return $normalized;
    }

    private function validateVisitHours(array $value): array
    {
        if (array_keys($value) !== [0, 1]) {
            throw new InvalidArgumentException('Setting schedule.visit_hours harus berisi dua jam.');
        }

        return $this->validateTimeRange('schedule.visit_hours', $value);
    }

    private function validatePrayerOffsets(array $value): array
    {
        $expected = ['sebelum', 'setelah', 'habis', 'sekitar'];

        if (! $this->hasExactKeys($value, $expected)) {
            throw new InvalidArgumentException('Setting prayer.offsets_min tidak lengkap.');
        }

        $normalized = [];

        foreach ($expected as $name) {
            $offset = $value[$name];

            if (! is_int($offset) || $offset < -240 || $offset > 240) {
                throw new InvalidArgumentException("Offset salat {$name} harus berupa bilangan bulat -240 sampai 240.");
            }

            $normalized[$name] = $offset;
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $value
     * @param  list<string>  $expected
     */
    private function hasExactKeys(array $value, array $expected): bool
    {
        $actualKeys = array_keys($value);
        sort($actualKeys);
        sort($expected);

        return $actualKeys === $expected;
    }

    private function validateTimeRange(string $key, mixed $value): array
    {
        if (! is_array($value) || array_keys($value) !== [0, 1]) {
            throw new InvalidArgumentException("Setting {$key} harus berisi dua jam.");
        }

        $start = $this->validateTime($key, $value[0]);
        $end = $this->validateTime($key, $value[1]);

        if ($start >= $end) {
            throw new InvalidArgumentException("Setting {$key} harus memiliki jam mulai sebelum jam selesai.");
        }

        return [$start, $end];
    }
}
