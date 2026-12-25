<?php

namespace App\Services\Parser\Ai;

use App\Services\Parser\Text\MaskedConversation;
use JsonException;
use RuntimeException;

/**
 * Penyedia AI palsu untuk tes dan evaluasi offline.
 *
 * Respons dibaca dari peta hash teks tersamar => keluaran JSON. Bila peta hanya
 * berisi satu respons atau kunci "default", respons itu dipakai sebagai cadangan.
 */
final class FakeAiParser implements AiParser
{
    /**
     * @param  array<string, mixed>  $responses
     */
    public function __construct(
        private readonly ParseResultSchema $schema,
        private readonly array $responses = [],
    ) {}

    public static function fromFile(string $path, ?ParseResultSchema $schema = null): self
    {
        if (! is_file($path)) {
            throw new RuntimeException("Berkas respons AI palsu tidak ditemukan: {$path}.");
        }

        try {
            $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException("Berkas respons AI palsu tidak valid: {$path}.", 0, $exception);
        }

        if (! is_array($decoded)) {
            throw new RuntimeException("Berkas respons AI palsu harus berupa objek: {$path}.");
        }

        if (isset($decoded['responses']) && is_array($decoded['responses'])) {
            $decoded = $decoded['responses'];
        }

        return new self($schema ?? new ParseResultSchema, $decoded);
    }

    public function parse(AiParseRequest $request): AiParseResult
    {
        $key = self::keyFor($request->conversation);
        $response = $this->responses[$key]
            ?? $this->responses['default']
            ?? (count($this->responses) === 1 ? reset($this->responses) : null);

        if ($response === null) {
            throw new AiInvalidOutputException(['fake_respons_tidak_ada']);
        }

        if (is_string($response)) {
            try {
                $response = json_decode($response, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new AiInvalidOutputException(['fake_json_rusak']);
            }
        }

        if (! is_array($response)) {
            throw new AiInvalidOutputException(['fake_respons_tidak_valid']);
        }

        return $this->schema->validate($response, $request->bubbleCount());
    }

    public static function keyFor(MaskedConversation $conversation): string
    {
        return hash('sha256', trim($conversation->aiText));
    }
}
