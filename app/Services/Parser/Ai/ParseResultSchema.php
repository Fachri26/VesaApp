<?php

namespace App\Services\Parser\Ai;

use Illuminate\Support\Facades\Validator;
use JsonException;

final class ParseResultSchema
{
    private const PHONE_PATTERN = '/(?<![\d])(?:\+62|62|0)[\s\-().]?(?:\d[\s\-().]?){7,13}\d(?![\d])/u';

    private const ENTRY_KEYS = [
        'jenis',
        'klien',
        'tanggal',
        'waktu',
        'lokasi',
        'masalah',
        'pekerjaan',
        'nominal',
        'kategori',
        'nama_barang',
        'pemasok',
        'status_bayar',
        'keyakinan',
        'catatan',
    ];

    private const NESTED_KEYS = [
        'klien' => ['placeholder', 'nama_mentah'],
        'tanggal' => ['teks', 'bubble_index'],
        'waktu' => ['teks', 'penanda_salat', 'keterangan', 'bubble_index'],
        'nominal' => ['teks', 'bubble_index'],
        'keyakinan' => ['jenis', 'klien', 'tanggal', 'waktu', 'nominal', 'kategori', 'keseluruhan'],
    ];

    private const FORBIDDEN_KEYS = [
        'nomor_mentah',
        'telepon',
        'phone',
        'nomor_telepon',
        'no_hp',
        'nomor_hp',
        'telp',
        'whatsapp',
    ];

    private const ABSOLUTE_DATE_PATTERNS = [
        '/\b\d{4}-\d{2}-\d{2}\b/',
        '/\b\d{1,2}[\/\-]\d{1,2}[\/\-]\d{2,4}\b/',
        '/\b(?:19|20)\d{2}\b/',
    ];

    public function decode(string $raw, int $bubbleCount): AiParseResult
    {
        $text = trim($raw);

        if ($text === '') {
            throw new AiInvalidOutputException(['json_kosong']);
        }

        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/is', $text, $matches) === 1) {
            $text = trim($matches[1]);
        } elseif (preg_match('/```(?:json)?\s*(\{.*\})\s*```/is', $text, $matches) === 1) {
            $text = trim($matches[1]);
        }

        try {
            $decoded = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new AiInvalidOutputException(['json_rusak']);
        }

        return $this->validate($decoded, $bubbleCount);
    }

    public function validate(mixed $decoded, int $bubbleCount): AiParseResult
    {
        if (! is_array($decoded) || array_is_list($decoded)) {
            throw new AiInvalidOutputException(['akar_bukan_objek']);
        }

        $errors = [];

        foreach (array_keys($decoded) as $key) {
            if ($key !== 'entries') {
                $errors[] = 'field_asing:'.$key;
            }
        }

        if (! array_key_exists('entries', $decoded) || ! is_array($decoded['entries']) || ! array_is_list($decoded['entries'])) {
            $errors[] = 'entries_tidak_valid';
        }

        if ($errors !== []) {
            throw new AiInvalidOutputException($errors);
        }

        $rawEntries = $decoded['entries'];

        if ($rawEntries === []) {
            return new AiParseResult(
                [$this->emptyEntry()],
                0.0,
                false,
            );
        }

        $rules = $this->entryRules($bubbleCount);
        $entries = [];

        foreach ($rawEntries as $index => $entry) {
            if (! is_array($entry) || array_is_list($entry)) {
                $errors[] = "entries.{$index}_bukan_objek";

                continue;
            }

            $keyErrors = $this->checkKeys($entry, "entries.{$index}");
            $errors = array_merge($errors, $keyErrors);

            if ($keyErrors !== []) {
                continue;
            }

            $validator = Validator::make($entry, $rules);

            if ($validator->fails()) {
                foreach ($validator->errors()->keys() as $field) {
                    $errors[] = "entries.{$index}.{$field}";
                }

                continue;
            }

            $valueErrors = $this->checkValues($entry, "entries.{$index}");
            $errors = array_merge($errors, $valueErrors);

            if ($valueErrors !== []) {
                continue;
            }

            $entries[] = $this->normalizeEntry($validator->validated());
        }

        if ($errors !== []) {
            throw new AiInvalidOutputException(array_values(array_unique($errors)));
        }

        $confidences = array_map(
            static fn (array $entry): float => (float) $entry['keyakinan']['keseluruhan'],
            $entries,
        );

        $maxEntries = max(1, (int) config('ai.max_entries', 3));

        return new AiParseResult(
            $entries,
            $confidences === [] ? 0.0 : min($confidences),
            count($entries) > $maxEntries,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function emptyEntry(string $jenis = 'tidak_ada'): array
    {
        return [
            'jenis' => $jenis,
            'klien' => ['placeholder' => null, 'nama_mentah' => null],
            'tanggal' => ['teks' => null, 'bubble_index' => null],
            'waktu' => [
                'teks' => null,
                'penanda_salat' => null,
                'keterangan' => null,
                'bubble_index' => null,
            ],
            'lokasi' => null,
            'masalah' => null,
            'pekerjaan' => null,
            'nominal' => ['teks' => null, 'bubble_index' => null],
            'kategori' => null,
            'nama_barang' => null,
            'pemasok' => null,
            'status_bayar' => null,
            'keyakinan' => [
                'jenis' => 0.0,
                'klien' => 0.0,
                'tanggal' => 0.0,
                'waktu' => 0.0,
                'nominal' => 0.0,
                'kategori' => 0.0,
                'keseluruhan' => 0.0,
            ],
            'catatan' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function entryRules(int $bubbleCount): array
    {
        $schema = config('ai.schema', []);
        $jenis = implode(',', (array) ($schema['jenis'] ?? []));
        $pekerjaan = implode(',', (array) ($schema['pekerjaan'] ?? []));
        $kategori = implode(',', (array) ($schema['kategori'] ?? []));
        $penandaSalat = implode(',', (array) ($schema['penanda_salat'] ?? []));
        $keterangan = implode(',', (array) ($schema['keterangan'] ?? []));
        $statusBayar = implode(',', (array) ($schema['status_bayar'] ?? []));
        $maxIndex = max(0, $bubbleCount - 1);

        $bubbleIndexRule = $bubbleCount > 0
            ? ['present', 'nullable', 'integer', 'min:0', "max:{$maxIndex}"]
            : ['present', 'nullable', 'integer', 'min:0', 'max:-1'];

        return [
            'jenis' => ['required', 'string', "in:{$jenis}"],
            'klien' => ['present', 'array'],
            'klien.placeholder' => ['present', 'nullable', 'string'],
            'klien.nama_mentah' => ['present', 'nullable', 'string'],
            'tanggal' => ['present', 'array'],
            'tanggal.teks' => ['present', 'nullable', 'string'],
            'tanggal.bubble_index' => $bubbleIndexRule,
            'waktu' => ['present', 'array'],
            'waktu.teks' => ['present', 'nullable', 'string'],
            'waktu.penanda_salat' => ['present', 'nullable', 'string', "in:{$penandaSalat}"],
            'waktu.keterangan' => ['present', 'nullable', 'string', "in:{$keterangan}"],
            'waktu.bubble_index' => $bubbleIndexRule,
            'lokasi' => ['present', 'nullable', 'string'],
            'masalah' => ['present', 'nullable', 'string'],
            'pekerjaan' => ['present', 'nullable', 'string', "in:{$pekerjaan}"],
            'nominal' => ['present', 'array'],
            'nominal.teks' => ['present', 'nullable', 'string'],
            'nominal.bubble_index' => $bubbleIndexRule,
            'kategori' => ['present', 'nullable', 'string', "in:{$kategori}"],
            'nama_barang' => ['present', 'nullable', 'string'],
            'pemasok' => ['present', 'nullable', 'string'],
            'status_bayar' => ['present', 'nullable', 'string', "in:{$statusBayar}"],
            'keyakinan' => ['present', 'array'],
            'keyakinan.jenis' => ['required', 'numeric', 'between:0,1'],
            'keyakinan.klien' => ['required', 'numeric', 'between:0,1'],
            'keyakinan.tanggal' => ['required', 'numeric', 'between:0,1'],
            'keyakinan.waktu' => ['required', 'numeric', 'between:0,1'],
            'keyakinan.nominal' => ['required', 'numeric', 'between:0,1'],
            'keyakinan.kategori' => ['required', 'numeric', 'between:0,1'],
            'keyakinan.keseluruhan' => ['required', 'numeric', 'between:0,1'],
            'catatan' => ['present', 'nullable', 'string'],
        ];
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return list<string>
     */
    private function checkKeys(array $entry, string $prefix): array
    {
        $errors = [];

        foreach (array_keys($entry) as $key) {
            if (in_array($key, self::FORBIDDEN_KEYS, true)) {
                $errors[] = "{$prefix}.field_terlarang:{$key}";
            } elseif (! in_array($key, self::ENTRY_KEYS, true)) {
                $errors[] = "{$prefix}.field_asing:{$key}";
            }
        }

        foreach (self::NESTED_KEYS as $parent => $allowed) {
            if (! array_key_exists($parent, $entry) || ! is_array($entry[$parent])) {
                continue;
            }

            foreach (array_keys($entry[$parent]) as $key) {
                if (in_array($key, self::FORBIDDEN_KEYS, true)) {
                    $errors[] = "{$prefix}.{$parent}.field_terlarang:{$key}";
                } elseif (! in_array($key, $allowed, true)) {
                    $errors[] = "{$prefix}.{$parent}.field_asing:{$key}";
                }
            }
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return list<string>
     */
    private function checkValues(array $entry, string $prefix): array
    {
        $errors = [];

        array_walk_recursive($entry, static function (mixed $value, int|string $key) use (&$errors, $prefix): void {
            if (! is_string($value)) {
                return;
            }

            if (preg_match(self::PHONE_PATTERN, $value) === 1) {
                $errors[] = "{$prefix}.nomor_telepon";
            }
        });

        $tanggalTeks = $entry['tanggal']['teks'] ?? null;

        if (is_string($tanggalTeks)) {
            foreach (self::ABSOLUTE_DATE_PATTERNS as $pattern) {
                if (preg_match($pattern, $tanggalTeks) === 1) {
                    $errors[] = "{$prefix}.tanggal_absolut";
                    break;
                }
            }
        }

        return array_values(array_unique($errors));
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function normalizeEntry(array $validated): array
    {
        $normalized = $this->emptyEntry((string) $validated['jenis']);

        $normalized['klien'] = [
            'placeholder' => $this->nullableString($validated['klien']['placeholder'] ?? null),
            'nama_mentah' => $this->nullableString($validated['klien']['nama_mentah'] ?? null),
        ];

        $normalized['tanggal'] = [
            'teks' => $this->nullableString($validated['tanggal']['teks'] ?? null),
            'bubble_index' => $this->nullableInt($validated['tanggal']['bubble_index'] ?? null),
        ];

        $normalized['waktu'] = [
            'teks' => $this->nullableString($validated['waktu']['teks'] ?? null),
            'penanda_salat' => $this->nullableString($validated['waktu']['penanda_salat'] ?? null),
            'keterangan' => $this->nullableString($validated['waktu']['keterangan'] ?? null),
            'bubble_index' => $this->nullableInt($validated['waktu']['bubble_index'] ?? null),
        ];

        $normalized['lokasi'] = $this->nullableString($validated['lokasi'] ?? null);
        $normalized['masalah'] = $this->nullableString($validated['masalah'] ?? null);
        $normalized['pekerjaan'] = $this->nullableString($validated['pekerjaan'] ?? null);

        $normalized['nominal'] = [
            'teks' => $this->nullableString($validated['nominal']['teks'] ?? null),
            'bubble_index' => $this->nullableInt($validated['nominal']['bubble_index'] ?? null),
        ];

        $normalized['kategori'] = $this->nullableString($validated['kategori'] ?? null);
        $normalized['nama_barang'] = $this->nullableString($validated['nama_barang'] ?? null);
        $normalized['pemasok'] = $this->nullableString($validated['pemasok'] ?? null);
        $normalized['status_bayar'] = $this->nullableString($validated['status_bayar'] ?? null);

        $normalized['keyakinan'] = [
            'jenis' => (float) $validated['keyakinan']['jenis'],
            'klien' => (float) $validated['keyakinan']['klien'],
            'tanggal' => (float) $validated['keyakinan']['tanggal'],
            'waktu' => (float) $validated['keyakinan']['waktu'],
            'nominal' => (float) $validated['keyakinan']['nominal'],
            'kategori' => (float) $validated['keyakinan']['kategori'],
            'keseluruhan' => (float) $validated['keyakinan']['keseluruhan'],
        ];

        $normalized['catatan'] = $this->nullableString($validated['catatan'] ?? null);

        return $normalized;
    }

    private function nullableString(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    private function nullableInt(mixed $value): ?int
    {
        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : null);
    }
}
