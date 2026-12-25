<?php

namespace Tests\Unit\Parser\Text;

use App\Services\Parser\Header\ConversationHeaderParser;
use App\Services\Parser\Header\HeaderContext;
use App\Services\Parser\Header\ParsedConversation;
use App\Services\Parser\Text\MaskContext;
use App\Services\Parser\Text\Masker;
use App\Support\Wib;
use Tests\TestCase;

class MaskerTest extends TestCase
{
    public function test_ai_input_never_contains_phone_numbers_but_keeps_address_and_problem(): void
    {
        $conversation = $this->conversation(
            "16/12/26 20.43 - Pak Teknisi Fiktif: Bu Pelanggan minta servis laptop di Jl. Melati No. 5, hubungi 0812-3456-7890 ya\n".
            '16/12/26 20.45 - Bu Fiktif: Laptop tidak menyala, telepon +62 812 3456 7890',
        );

        $ctx = new MaskContext(knownClients: ['Bu Pelanggan'], addresses: ['Jl. Melati No. 5']);
        $masked = (new Masker)->maskForAi($conversation, $ctx);

        $this->assertStringNotContainsString('0812', $masked->aiText);
        $this->assertStringNotContainsString('3456', $masked->aiText);
        $this->assertStringNotContainsString('812 3456', $masked->aiText);
        $this->assertStringNotContainsString('Pak Teknisi Fiktif', $masked->aiText);
        $this->assertStringNotContainsString('Bu Pelanggan', $masked->aiText);
        $this->assertStringContainsString('KLIEN-DIKENAL-1', $masked->aiText);
        $this->assertStringContainsString('TEKNISI', $masked->aiText);
        $this->assertStringContainsString('KLIEN-1', $masked->aiText);
        $this->assertStringContainsString('Jl. Melati No. 5', $masked->aiText);
        $this->assertStringContainsString('Laptop tidak menyala', $masked->aiText);
    }

    public function test_audit_text_hides_names_phones_and_addresses_with_tokens(): void
    {
        $conversation = $this->conversation(
            "16/12/26 20.43 - Pak Teknisi Fiktif: Bu Pelanggan minta servis laptop di Jl. Melati No. 5, hubungi 0812-3456-7890\n".'16/12/26 20.45 - Bu Fiktif: Siap saya cek',
        );

        $ctx = new MaskContext(knownClients: ['Bu Pelanggan'], addresses: ['Jl. Melati No. 5']);
        $masked = (new Masker)->maskForAi($conversation, $ctx);

        $this->assertStringNotContainsString('Pak Teknisi Fiktif', $masked->auditText);
        $this->assertStringNotContainsString('Bu Pelanggan', $masked->auditText);
        $this->assertStringNotContainsString('0812-3456-7890', $masked->auditText);
        $this->assertStringNotContainsString('Jl. Melati No. 5', $masked->auditText);
        $this->assertStringContainsString('TELP-1', $masked->auditText);
        $this->assertStringContainsString('ALAMAT-1', $masked->auditText);
        $this->assertStringContainsString('KLIEN-DIKENAL-1', $masked->auditText);
        $this->assertStringContainsString('KLIEN-1', $masked->auditText);
    }

    public function test_known_client_name_uses_word_boundaries(): void
    {
        $conversation = $this->conversation(
            '16/12/26 20.43 - Pak Teknisi Fiktif: Janji Ani besok, bu Ani minta dicek',
        );

        $ctx = new MaskContext(knownClients: ['Ani']);
        $masked = (new Masker)->maskForAi($conversation, $ctx);

        $this->assertStringContainsString('Janji', $masked->aiText);
        $this->assertStringContainsString('KLIEN-DIKENAL-1', $masked->aiText);
        $this->assertStringNotContainsString(' bu Ani', $masked->aiText);
    }

    public function test_restore_returns_original_values_and_rejects_injected_phone_and_forbidden_fields(): void
    {
        $conversation = $this->conversation(
            "16/12/26 20.43 - Pak Teknisi Fiktif: Bu Pelanggan minta beli ram, hubungi 0812-3456-7890\n".'16/12/26 20.45 - Bu Fiktif: Siap saya cek',
        );

        $ctx = new MaskContext(knownClients: ['Bu Pelanggan']);
        $masker = new Masker;
        $masked = $masker->maskForAi($conversation, $ctx);

        $this->assertStringContainsString('KLIEN-1', $masked->aiText);

        $restored = $masker->restore([
            'entries' => [[
                'jenis' => 'pengeluaran',
                'klien' => ['placeholder' => 'KLIEN-DIKENAL-1', 'nama_mentah' => 'KLIEN-1'],
                'catatan' => 'hubungi 0812-3456-7890 atau TELP-99',
                'nomor_mentah' => '0812-3456-7890',
                'telepon' => '+62 812 3456 7890',
            ]],
        ], $ctx);

        $entry = $restored['entries'][0];
        $this->assertSame('Bu Pelanggan', $entry['klien']['placeholder']);
        $this->assertSame('Bu Fiktif', $entry['klien']['nama_mentah']);
        $this->assertArrayNotHasKey('nomor_mentah', $entry);
        $this->assertArrayNotHasKey('telepon', $entry);
        $this->assertStringNotContainsString('0812', $entry['catatan']);
        $this->assertStringNotContainsString('3456', $entry['catatan']);
        $this->assertStringContainsString('token_tidak_dikenal', implode(',', $restored['_restore_ambiguities']));
    }

    public function test_restore_of_plain_text_has_no_ambiguity_marker(): void
    {
        $conversation = $this->conversation(
            '16/12/26 20.43 - Pak Teknisi Fiktif: Bu Pelanggan minta beli ram',
        );

        $ctx = new MaskContext(knownClients: ['Bu Pelanggan']);
        $masker = new Masker;
        $masker->maskForAi($conversation, $ctx);

        $restored = $masker->restore([
            'entries' => [[
                'klien' => ['placeholder' => 'KLIEN-DIKENAL-1'],
                'catatan' => 'beli ram 250rb buat KLIEN-DIKENAL-1',
            ]],
        ], $ctx);

        $this->assertSame('beli ram 250rb buat Bu Pelanggan', $restored['entries'][0]['catatan']);
        $this->assertArrayNotHasKey('_restore_ambiguities', $restored);
    }

    public function test_expansion_marks_only_ambiguous_bubbles(): void
    {
        $conversation = $this->conversation(
            "16/12/26 20.43 - Pak Teknisi Fiktif: beli ram 250rb buat bu X\n".
            '16/12/26 20.45 - Bu Fiktif: d rumah ya',
        );

        $ctx = new MaskContext;
        $masked = (new Masker)->maskForAi($conversation, $ctx);

        $this->assertStringContainsString('beli ram 250rb untuk bu X', $masked->bubbles[0]->text);
        $this->assertNotContains('singkatan_ambigu:d', $masked->bubbles[0]->ambiguities);
        $this->assertSame('di rumah ya', $masked->bubbles[1]->text);
        $this->assertContains('singkatan_ambigu:d', $masked->bubbles[1]->ambiguities);
    }

    private function conversation(string $text): ParsedConversation
    {
        return (new ConversationHeaderParser)->parse($text, new HeaderContext(
            receivedAt: Wib::parse('2026-12-24 08:00:00'),
            technicianNames: ['Pak Teknisi Fiktif'],
            phoneDateOrder: 'dmy',
        ));
    }
}
