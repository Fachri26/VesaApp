<?php

namespace Tests\Unit\Parser\Ai;

use App\Services\Parser\Ai\AiInvalidOutputException;
use App\Services\Parser\Ai\ParseResultSchema;
use Tests\TestCase;

class ParseResultSchemaTest extends TestCase
{
    public function test_valid_ashar_fixture_passes_with_prayer_marker_and_no_absolute_date(): void
    {
        $result = (new ParseResultSchema)->validate([
            'entries' => [$this->entry([
                'tanggal' => ['teks' => 'Rabu', 'bubble_index' => 0],
                'waktu' => [
                    'teks' => null,
                    'penanda_salat' => 'ashar',
                    'keterangan' => 'setelah',
                    'bubble_index' => 0,
                ],
            ])],
        ], 2);

        $entry = $result->entries[0];
        $this->assertSame('ashar', $entry['waktu']['penanda_salat']);
        $this->assertSame('setelah', $entry['waktu']['keterangan']);
        $this->assertSame('Rabu', $entry['tanggal']['teks']);
        $this->assertSame(0, $entry['tanggal']['bubble_index']);
        $this->assertSame(0.9, $result->confidence);
        $this->assertFalse($result->exceedsMaxEntries);
    }

    public function test_foreign_enum_is_rejected(): void
    {
        $this->expectException(AiInvalidOutputException::class);

        (new ParseResultSchema)->validate([
            'entries' => [$this->entry(['jenis' => 'jalan_jalan'])],
        ], 1);
    }

    public function test_out_of_range_bubble_index_is_rejected(): void
    {
        $this->expectException(AiInvalidOutputException::class);

        (new ParseResultSchema)->validate([
            'entries' => [$this->entry(['nominal' => ['teks' => '250rb', 'bubble_index' => 2]])],
        ], 2);
    }

    public function test_broken_json_is_rejected(): void
    {
        $this->expectException(AiInvalidOutputException::class);

        (new ParseResultSchema)->decode('{"entries": [', 1);
    }

    public function test_absolute_date_computed_by_ai_is_rejected(): void
    {
        $this->expectException(AiInvalidOutputException::class);

        (new ParseResultSchema)->validate([
            'entries' => [$this->entry([
                'tanggal' => ['teks' => '2026-12-23', 'bubble_index' => 0],
            ])],
        ], 1);
    }

    public function test_injected_nomor_mentah_phone_number_and_foreign_field_are_rejected(): void
    {
        foreach ([
            ['nomor_mentah' => '0812-3456-7890'],
            ['telepon' => '0812-3456-7890'],
            ['field_aneh' => 'x'],
            ['catatan' => 'hubungi 0812-3456-7890'],
        ] as $override) {
            try {
                (new ParseResultSchema)->validate([
                    'entries' => [$this->entry($override)],
                ], 1);
                $this->fail('Override seharusnya ditolak: '.json_encode($override));
            } catch (AiInvalidOutputException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_markdown_fenced_json_is_extracted_once(): void
    {
        $json = json_encode(['entries' => [$this->entry()]], JSON_THROW_ON_ERROR);
        $raw = "Berikut hasilnya:\n```json\n{$json}\n```";

        $result = (new ParseResultSchema)->decode($raw, 1);

        $this->assertCount(1, $result->entries);
        $this->assertSame('jadwal', $result->entries[0]['jenis']);
    }

    public function test_empty_entries_become_single_tidak_ada_entry(): void
    {
        $result = (new ParseResultSchema)->validate(['entries' => []], 2);

        $this->assertCount(1, $result->entries);
        $this->assertSame('tidak_ada', $result->entries[0]['jenis']);
        $this->assertFalse($result->hasEntries());
    }

    public function test_more_than_three_entries_is_flagged_not_silently_trimmed(): void
    {
        $result = (new ParseResultSchema)->validate([
            'entries' => [$this->entry(), $this->entry(), $this->entry(), $this->entry()],
        ], 1);

        $this->assertCount(4, $result->entries);
        $this->assertTrue($result->exceedsMaxEntries);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function entry(array $overrides = []): array
    {
        $base = [
            'jenis' => 'jadwal',
            'klien' => ['placeholder' => 'KLIEN-DIKENAL-1', 'nama_mentah' => null],
            'tanggal' => ['teks' => 'besok', 'bubble_index' => 0],
            'waktu' => ['teks' => 'pagi', 'penanda_salat' => null, 'keterangan' => null, 'bubble_index' => 0],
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
        ];

        return array_replace_recursive($base, $overrides);
    }
}
