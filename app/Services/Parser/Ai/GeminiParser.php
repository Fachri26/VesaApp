<?php

namespace App\Services\Parser\Ai;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

final class GeminiParser implements AiParser
{
    public function __construct(
        private readonly ParseResultSchema $schema,
    ) {}

    public function parse(AiParseRequest $request): AiParseResult
    {
        $apiKey = trim((string) config('ai.gemini.api_key', ''));

        if ($apiKey === '') {
            throw new AiUnavailableException('Kunci API Gemini belum dikonfigurasi.');
        }

        $baseUrl = rtrim((string) config('ai.gemini.base_url', 'https://generativelanguage.googleapis.com'), '/');
        $model = trim((string) config('ai.gemini.model', 'gemini-2.5-flash-lite'));

        if ($baseUrl === '' || $model === '') {
            throw new AiUnavailableException('Konfigurasi Gemini belum lengkap.');
        }

        $payload = [
            'systemInstruction' => [
                'parts' => [
                    ['text' => $this->systemPrompt($request)],
                ],
            ],
            'contents' => [
                [
                    'role' => 'user',
                    'parts' => [
                        ['text' => $this->userPrompt($request)],
                    ],
                ],
            ],
            'generationConfig' => [
                'temperature' => 0,
                'responseMimeType' => 'application/json',
                'maxOutputTokens' => max(256, (int) config('ai.gemini.max_output_tokens', 2048)),
            ],
        ];

        try {
            $response = Http::withHeaders([
                'x-goog-api-key' => $apiKey,
                'Accept' => 'application/json',
            ])
                ->timeout(max(1, (int) config('ai.gemini.timeout_seconds', 30)))
                ->connectTimeout(max(1, (int) config('ai.gemini.connect_timeout_seconds', 10)))
                ->post("{$baseUrl}/v1beta/models/{$model}:generateContent", $payload);
        } catch (ConnectionException $exception) {
            throw new AiUnavailableException('Tidak dapat terhubung ke penyedia AI.', $exception);
        }

        if ($response->failed()) {
            throw new AiUnavailableException('Penyedia AI mengembalikan status '.$response->status().'.');
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw new AiInvalidOutputException(['respons_bukan_json']);
        }

        $text = $this->candidateText($data);

        if ($text === null) {
            throw new AiInvalidOutputException(['kandidat_kosong']);
        }

        return $this->schema->decode($text, $request->bubbleCount());
    }

    public function systemPrompt(AiParseRequest $request): string
    {
        $template = $this->readPromptFile((string) config('ai.prompts.system', resource_path('prompts/parser/system.md')));

        return strtr($template, [
            '{{tanggal_hari_ini_wib}}' => $request->todayWibString(),
            '{{placeholder_klien}}' => $this->placeholderList($request),
            '{{kategori_pengeluaran}}' => implode(', ', $this->categories($request)),
            '{{skema_json}}' => $this->schemaJson(),
            '{{few_shot}}' => $this->fewShot(),
        ]);
    }

    public function userPrompt(AiParseRequest $request): string
    {
        $lines = [
            'Tanggal hari ini (WIB): '.$request->todayWibString(),
            'Jumlah bubble: '.$request->bubbleCount(),
            'Placeholder klien yang dikenal: '.$this->placeholderList($request),
            'Kategori pengeluaran: '.implode(', ', $this->categories($request)),
            '',
            'Percakapan tersamar:',
            $request->conversation->aiText,
        ];

        return implode("\n", $lines);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function candidateText(array $data): ?string
    {
        $parts = $data['candidates'][0]['content']['parts'] ?? null;

        if (! is_array($parts)) {
            return null;
        }

        $text = '';

        foreach ($parts as $part) {
            if (is_array($part) && is_string($part['text'] ?? null)) {
                $text .= $part['text'];
            }
        }

        return trim($text) === '' ? null : $text;
    }

    private function placeholderList(AiParseRequest $request): string
    {
        $placeholders = array_values(array_filter(array_map(
            static fn (mixed $value): string => trim((string) $value),
            $request->clientPlaceholders,
        ), static fn (string $value): bool => $value !== ''));

        return $placeholders === [] ? '(tidak ada)' : implode(', ', $placeholders);
    }

    /**
     * @return list<string>
     */
    private function categories(AiParseRequest $request): array
    {
        $categories = $request->categories !== []
            ? $request->categories
            : (array) config('ai.schema.kategori', []);

        return array_values(array_map(static fn (mixed $value): string => (string) $value, $categories));
    }

    private function schemaJson(): string
    {
        $schema = (array) config('ai.schema', []);

        $description = [
            'root' => ['entries' => 'array maksimal '.(int) config('ai.max_entries', 3)],
            'entry' => [
                'jenis' => 'wajib, enum: '.implode('|', (array) ($schema['jenis'] ?? [])),
                'klien' => ['placeholder' => 'string|null', 'nama_mentah' => 'string|null'],
                'tanggal' => ['teks' => 'string relatif|null', 'bubble_index' => 'int|null'],
                'waktu' => [
                    'teks' => 'string|null',
                    'penanda_salat' => 'enum|null: '.implode('|', (array) ($schema['penanda_salat'] ?? [])),
                    'keterangan' => 'enum|null: '.implode('|', (array) ($schema['keterangan'] ?? [])),
                    'bubble_index' => 'int|null',
                ],
                'lokasi' => 'string|null',
                'masalah' => 'string|null',
                'pekerjaan' => 'enum|null: '.implode('|', (array) ($schema['pekerjaan'] ?? [])),
                'nominal' => ['teks' => 'string|null', 'bubble_index' => 'int|null'],
                'kategori' => 'enum|null: '.implode('|', (array) ($schema['kategori'] ?? [])),
                'nama_barang' => 'string|null',
                'pemasok' => 'string|null',
                'status_bayar' => 'enum|null: '.implode('|', (array) ($schema['status_bayar'] ?? [])),
                'keyakinan' => 'objek angka 0..1 untuk jenis, klien, tanggal, waktu, nominal, kategori, keseluruhan',
                'catatan' => 'string|null',
            ],
        ];

        return json_encode($description, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }

    private function fewShot(): string
    {
        $path = (string) config('ai.prompts.few_shot', resource_path('prompts/parser/few_shot.json'));
        $raw = $this->readPromptFile($path);
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($decoded)) {
            throw new AiUnavailableException('Berkas few-shot parser tidak valid.');
        }

        return json_encode($decoded, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }

    private function readPromptFile(string $path): string
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new AiUnavailableException('Berkas prompt parser tidak ditemukan.');
        }

        $content = file_get_contents($path);

        if ($content === false) {
            throw new AiUnavailableException('Berkas prompt parser tidak dapat dibaca.');
        }

        return $content;
    }
}
