<?php

namespace Tests\Unit\Parser\Ai;

use App\Services\Parser\Ai\AiInvalidOutputException;
use App\Services\Parser\Ai\AiParseRequest;
use App\Services\Parser\Ai\AiUnavailableException;
use App\Services\Parser\Ai\GeminiParser;
use App\Services\Parser\Header\ConversationHeaderParser;
use App\Services\Parser\Header\HeaderContext;
use App\Services\Parser\Text\MaskContext;
use App\Services\Parser\Text\Masker;
use App\Support\Wib;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GeminiParserTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'ai.gemini.api_key' => 'test-key',
            'ai.gemini.base_url' => 'https://gemini.test',
            'ai.gemini.model' => 'gemini-test',
        ]);
    }

    public function test_request_has_no_phone_or_real_names_and_contains_today_wib_and_categories(): void
    {
        Http::fake([
            '*' => Http::response($this->providerResponse($this->entryJson([
                'tanggal' => ['teks' => 'Rabu', 'bubble_index' => 0],
                'waktu' => [
                    'teks' => null,
                    'penanda_salat' => 'ashar',
                    'keterangan' => 'setelah',
                    'bubble_index' => 0,
                ],
            ])), 200),
        ]);

        $request = $this->request(
            "16/12/26 20.43 - Pak Teknisi Fiktif: Bu Pelanggan minta servis laptop, hubungi 0812-3456-7890\n".
            '16/12/26 20.45 - Bu Fiktif: Rabu, abis ashar ya',
        );

        $result = app(GeminiParser::class)->parse($request);

        $entry = $result->entries[0];
        $this->assertSame('ashar', $entry['waktu']['penanda_salat']);
        $this->assertSame('setelah', $entry['waktu']['keterangan']);
        $this->assertSame(0, $entry['tanggal']['bubble_index']);

        Http::assertSent(function (Request $httpRequest): bool {
            $body = json_encode($httpRequest->data(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

            $this->assertStringNotContainsString('0812', $body);
            $this->assertStringNotContainsString('3456', $body);
            $this->assertStringNotContainsString('Pak Teknisi Fiktif', $body);
            $this->assertStringNotContainsString('Bu Pelanggan', $body);
            $this->assertStringNotContainsString('Bu Fiktif', $body);
            $this->assertStringContainsString('2026-12-24', $body);
            $this->assertStringContainsString('KLIEN-DIKENAL-1', $body);
            $this->assertStringContainsString('sparepart', $body);
            $this->assertStringContainsString('transport', $body);
            $this->assertSame('test-key', $httpRequest->header('x-goog-api-key')[0] ?? null);
            $this->assertStringNotContainsString('test-key', $httpRequest->url());

            return true;
        });
    }

    public function test_casual_chat_empty_entries_becomes_tidak_ada(): void
    {
        Http::fake([
            '*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => '{"entries": []}']]],
                ]],
            ], 200),
        ]);

        $result = app(GeminiParser::class)->parse($this->request('halo juga'));

        $this->assertSame('tidak_ada', $result->entries[0]['jenis']);
        $this->assertFalse($result->hasEntries());
    }

    public function test_provider_errors_are_temporary_and_do_not_leak_conversation(): void
    {
        foreach ([429, 500, 503] as $status) {
            Http::fake(['*' => Http::response(['error' => 'sibuk'], $status)]);

            try {
                app(GeminiParser::class)->parse($this->request('rahasia pelanggan 0812-3456-7890'));
                $this->fail('Status '.$status.' seharusnya menjadi AiUnavailableException.');
            } catch (AiUnavailableException $exception) {
                $this->assertStringNotContainsString('0812', $exception->getMessage());
                $this->assertStringNotContainsString('test-key', $exception->getMessage());
            }
        }

        Http::fake(static function (): never {
            throw new ConnectionException('timeout');
        });

        $this->expectException(AiUnavailableException::class);
        app(GeminiParser::class)->parse($this->request('halo'));
    }

    public function test_invalid_provider_output_raises_invalid_output_exception(): void
    {
        Http::fake([
            '*' => Http::response($this->providerResponse('{"entries": [{"jenis": "asing"}]}'), 200),
        ]);

        $this->expectException(AiInvalidOutputException::class);
        app(GeminiParser::class)->parse($this->request('besok servis laptop'));
    }

    public function test_missing_api_key_is_unavailable(): void
    {
        config(['ai.gemini.api_key' => '']);

        $this->expectException(AiUnavailableException::class);
        app(GeminiParser::class)->parse($this->request('besok servis laptop'));
    }

    private function request(string $text): AiParseRequest
    {
        $conversation = (new ConversationHeaderParser)->parse($text, new HeaderContext(
            receivedAt: Wib::parse('2026-12-24 08:00:00'),
            technicianNames: ['Pak Teknisi Fiktif'],
            phoneDateOrder: 'dmy',
        ));

        $ctx = new MaskContext(knownClients: ['Bu Pelanggan']);
        $masked = (new Masker)->maskForAi($conversation, $ctx);

        return new AiParseRequest(
            conversation: $masked,
            todayWib: Wib::parse('2026-12-24 08:00:00'),
            clientPlaceholders: array_values(array_filter(
                array_keys($masked->placeholders),
                static fn (string $token): bool => str_starts_with($token, 'KLIEN-DIKENAL-'),
            )),
            categories: (array) config('ai.schema.kategori'),
        );
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function entryJson(array $overrides = []): string
    {
        $entry = array_replace_recursive([
            'jenis' => 'jadwal',
            'klien' => ['placeholder' => 'KLIEN-DIKENAL-1', 'nama_mentah' => null],
            'tanggal' => ['teks' => 'Rabu', 'bubble_index' => 0],
            'waktu' => ['teks' => null, 'penanda_salat' => 'zuhur', 'keterangan' => 'setelah', 'bubble_index' => 0],
            'lokasi' => null,
            'masalah' => 'servis laptop',
            'pekerjaan' => 'laptop_komputer',
            'nominal' => ['teks' => null, 'bubble_index' => null],
            'kategori' => null,
            'nama_barang' => null,
            'pemasok' => null,
            'status_bayar' => null,
            'keyakinan' => [
                'jenis' => 0.95,
                'klien' => 0.9,
                'tanggal' => 0.9,
                'waktu' => 0.9,
                'nominal' => 0.0,
                'kategori' => 0.0,
                'keseluruhan' => 0.9,
            ],
            'catatan' => null,
        ], $overrides);

        return json_encode(['entries' => [$entry]], JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    private function providerResponse(string $text): array
    {
        return [
            'candidates' => [[
                'content' => ['parts' => [['text' => $text]]],
            ]],
        ];
    }
}
