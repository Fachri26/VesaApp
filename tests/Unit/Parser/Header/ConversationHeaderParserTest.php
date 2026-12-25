<?php

namespace Tests\Unit\Parser\Header;

use App\Services\Parser\Header\ConversationHeaderParser;
use App\Services\Parser\Header\HeaderContext;
use App\Services\Parser\Header\HeaderParseException;
use App\Services\Parser\Header\MessageBubble;
use App\Services\Parser\Header\ParsedConversation;
use App\Support\Wib;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class ConversationHeaderParserTest extends TestCase
{
    private ConversationHeaderParser $parser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->parser = new ConversationHeaderParser;
    }

    public function test_observed_format_month_day_without_year_parses_to_closest_year_utc(): void
    {
        $ctx = new HeaderContext(
            receivedAt: Wib::parse('2026-12-24 08:00:00'),
            technicianNames: ['Pak Andi'],
            phoneDateOrder: null,
        );

        $result = $this->parser->parse(
            '[12/16, 20:43] Bu X: Laptop tidak bisa menyala, minta dicek besok ya.',
            $ctx,
        );

        $this->assertTrue($result->hasHeader);
        $this->assertSame(ParsedConversation::DATE_ORDER_MDY, $result->dateOrder);
        $this->assertSame([], $result->ambiguities);
        $this->assertCount(1, $result->bubbles);

        $bubble = $result->bubbles[0];
        $this->assertSame(0, $bubble->index);
        $this->assertSame('Bu X', $bubble->speakerLabel);
        $this->assertSame(MessageBubble::ROLE_KLIEN, $bubble->speakerRole);
        $this->assertSame('UTC', $bubble->sentAt->timezoneName);
        $this->assertSame('2026-12-16 13:43:00', $bubble->sentAt->format('Y-m-d H:i:s'));
        $this->assertSame('Laptop tidak bisa menyala, minta dicek besok ya.', $bubble->body);
    }

    public function test_technician_role_matches_case_insensitively_and_trimmed(): void
    {
        $ctx = new HeaderContext(
            receivedAt: Wib::parse('2026-12-24 08:00:00'),
            technicianNames: ['  Pak Andi  '],
        );

        $result = $this->parser->parse(
            "[12/16, 20:43]  pak andi : Siap, saya datang\n[12/16, 20:45] Bu X: Terima kasih",
            $ctx,
        );

        $this->assertCount(2, $result->bubbles);
        $this->assertSame('pak andi', $result->bubbles[0]->speakerLabel);
        $this->assertSame(MessageBubble::ROLE_TEKNISI, $result->bubbles[0]->speakerRole);
        $this->assertSame(MessageBubble::ROLE_KLIEN, $result->bubbles[1]->speakerRole);
        $this->assertSame('2026-12-16 13:45:00', $result->bubbles[1]->sentAt->format('Y-m-d H:i:s'));
    }

    public function test_day_first_evidence_forces_dmy(): void
    {
        $ctx = new HeaderContext(receivedAt: Wib::parse('2026-12-24 08:00:00'));

        $result = $this->parser->parse('[13/12, 09:30] Bu X: halo', $ctx);

        $this->assertSame(ParsedConversation::DATE_ORDER_DMY, $result->dateOrder);
        $this->assertSame([], $result->ambiguities);
        $this->assertSame('2026-12-13 02:30:00', $result->bubbles[0]->sentAt->format('Y-m-d H:i:s'));
    }

    public function test_month_first_evidence_forces_mdy(): void
    {
        $ctx = new HeaderContext(receivedAt: Wib::parse('2026-12-24 08:00:00'));

        $result = $this->parser->parse('[12/16, 20:43] Bu X: halo', $ctx);

        $this->assertSame(ParsedConversation::DATE_ORDER_MDY, $result->dateOrder);
        $this->assertSame([], $result->ambiguities);
    }

    public function test_all_numbers_at_most_twelve_without_phone_order_is_ambiguous(): void
    {
        $ctx = new HeaderContext(receivedAt: Wib::parse('2026-12-24 08:00:00'), phoneDateOrder: null);

        $result = $this->parser->parse('[01/02, 09:00] Bu X: halo', $ctx);

        $this->assertTrue($result->hasHeader);
        $this->assertNull($result->dateOrder);
        $this->assertContains(ParsedConversation::AMBIGUITY_DATE_ORDER, $result->ambiguities);
        $this->assertCount(1, $result->bubbles);
        $this->assertSame('Bu X', $result->bubbles[0]->speakerLabel);
    }

    public function test_phone_date_order_resolves_ambiguous_paste(): void
    {
        $receivedAt = Wib::parse('2026-12-24 08:00:00');

        $mdy = $this->parser->parse(
            '[01/02, 09:00] Bu X: halo',
            new HeaderContext(receivedAt: $receivedAt, phoneDateOrder: 'mdy'),
        );

        $this->assertSame(ParsedConversation::DATE_ORDER_MDY, $mdy->dateOrder);
        $this->assertSame([], $mdy->ambiguities);
        $this->assertSame('2027-01-02 02:00:00', $mdy->bubbles[0]->sentAt->format('Y-m-d H:i:s'));

        $dmy = $this->parser->parse(
            '[01/02, 09:00] Bu X: halo',
            new HeaderContext(receivedAt: $receivedAt, phoneDateOrder: 'dmy'),
        );

        $this->assertSame(ParsedConversation::DATE_ORDER_DMY, $dmy->dateOrder);
        $this->assertSame([], $dmy->ambiguities);
        $this->assertSame('2027-02-01 02:00:00', $dmy->bubbles[0]->sentAt->format('Y-m-d H:i:s'));
    }

    public function test_year_rollover_across_december_january(): void
    {
        $decemberPaste = $this->parser->parse(
            '[12/30, 09:15] Bu X: halo',
            new HeaderContext(receivedAt: Wib::parse('2027-01-02 08:00:00')),
        );

        $this->assertSame(ParsedConversation::DATE_ORDER_MDY, $decemberPaste->dateOrder);
        $this->assertSame('2026-12-30 02:15:00', $decemberPaste->bubbles[0]->sentAt->format('Y-m-d H:i:s'));

        $januaryPaste = $this->parser->parse(
            '[01/02, 08:00] Bu X: halo',
            new HeaderContext(receivedAt: Wib::parse('2026-12-31 23:00:00'), phoneDateOrder: 'mdy'),
        );

        $this->assertSame('2027-01-02 01:00:00', $januaryPaste->bubbles[0]->sentAt->format('Y-m-d H:i:s'));
    }

    public function test_year_inference_uses_received_at_date_in_wib_not_utc(): void
    {
        $ctx = new HeaderContext(
            receivedAt: CarbonImmutable::parse('2026-07-02 18:00:00', 'UTC'),
            phoneDateOrder: 'mdy',
        );

        $this->assertSame('2026-07-03 01:00:00', $ctx->receivedAt->format('Y-m-d H:i:s'));

        $result = $this->parser->parse('[01/01, 10:00] Bu X: halo', $ctx);

        $this->assertSame('2027-01-01 03:00:00', $result->bubbles[0]->sentAt->format('Y-m-d H:i:s'));
    }

    public function test_continuation_lines_attach_and_system_lines_are_skipped(): void
    {
        $raw = implode("\n", [
            'Pesan dan panggilan terenkripsi dengan enkripsi end-to-end. Klik untuk info selengkapnya.',
            '[12/16, 20:43] Bu X: Halo Pak',
            'Laptop tidak bisa menyala',
            '[12/16, 20:44] Budi keluar',
            '[12/16, 20:45] Pak Andi: Siap, besok saya ke rumah',
            'Bawa charger juga',
            '[12/16, 20:46] Bu X: Pesan ini dihapus',
            '[12/17, 08:10] Bu X: Pagi pak',
        ]);

        $ctx = new HeaderContext(
            receivedAt: Wib::parse('2026-12-24 08:00:00'),
            technicianNames: ['Pak Andi'],
        );

        $result = $this->parser->parse($raw, $ctx);

        $this->assertTrue($result->hasHeader);
        $this->assertSame(ParsedConversation::DATE_ORDER_MDY, $result->dateOrder);
        $this->assertCount(3, $result->bubbles);

        $this->assertSame(0, $result->bubbles[0]->index);
        $this->assertSame(MessageBubble::ROLE_KLIEN, $result->bubbles[0]->speakerRole);
        $this->assertSame('2026-12-16 13:43:00', $result->bubbles[0]->sentAt->format('Y-m-d H:i:s'));
        $this->assertSame("Halo Pak\nLaptop tidak bisa menyala", $result->bubbles[0]->body);

        $this->assertSame(1, $result->bubbles[1]->index);
        $this->assertSame(MessageBubble::ROLE_TEKNISI, $result->bubbles[1]->speakerRole);
        $this->assertSame('2026-12-16 13:45:00', $result->bubbles[1]->sentAt->format('Y-m-d H:i:s'));
        $this->assertSame("Siap, besok saya ke rumah\nBawa charger juga", $result->bubbles[1]->body);

        $this->assertSame(2, $result->bubbles[2]->index);
        $this->assertSame('2026-12-17 01:10:00', $result->bubbles[2]->sentAt->format('Y-m-d H:i:s'));
        $this->assertSame('Pagi pak', $result->bubbles[2]->body);

        foreach ($result->bubbles as $bubble) {
            $this->assertStringNotContainsString('terenkripsi', $bubble->body);
            $this->assertStringNotContainsString('Budi keluar', $bubble->body);
            $this->assertStringNotContainsString('Pesan ini dihapus', $bubble->body);
        }
    }

    public function test_headerless_paste_returns_single_unknown_speaker_bubble_with_received_time(): void
    {
        $ctx = new HeaderContext(receivedAt: Wib::parse('2026-12-24 08:00:00'));

        $result = $this->parser->parse("Halo pak, laptop saya mati\nTolong dicek ya", $ctx);

        $this->assertFalse($result->hasHeader);
        $this->assertNull($result->dateOrder);
        $this->assertSame([], $result->ambiguities);
        $this->assertCount(1, $result->bubbles);

        $bubble = $result->bubbles[0];
        $this->assertSame(0, $bubble->index);
        $this->assertNull($bubble->speakerLabel);
        $this->assertSame(MessageBubble::ROLE_TIDAK_DIKETAHUI, $bubble->speakerRole);
        $this->assertSame('2026-12-24 01:00:00', $bubble->sentAt->format('Y-m-d H:i:s'));
        $this->assertSame("Halo pak, laptop saya mati\nTolong dicek ya", $bubble->body);
    }

    public function test_system_only_or_blank_text_yields_no_bubbles(): void
    {
        $ctx = new HeaderContext(receivedAt: Wib::parse('2026-12-24 08:00:00'));

        $encryptionOnly = $this->parser->parse(
            "\nPesan dan panggilan terenkripsi dengan enkripsi end-to-end.\n\n",
            $ctx,
        );

        $this->assertFalse($encryptionOnly->hasHeader);
        $this->assertSame([], $encryptionOnly->bubbles);
        $this->assertNull($encryptionOnly->dateOrder);

        $empty = $this->parser->parse("   \n\n ", $ctx);

        $this->assertFalse($empty->hasHeader);
        $this->assertSame([], $empty->bubbles);
    }

    public function test_android_format_with_two_digit_year_and_dot_time(): void
    {
        $ctx = new HeaderContext(receivedAt: Wib::parse('2026-12-24 08:00:00'));

        $result = $this->parser->parse('16/12/20 20.43 Bu X: isi pesan', $ctx);

        $this->assertTrue($result->hasHeader);
        $this->assertSame(ParsedConversation::DATE_ORDER_DMY, $result->dateOrder);
        $this->assertSame('2020-12-16 13:43:00', $result->bubbles[0]->sentAt->format('Y-m-d H:i:s'));
        $this->assertSame('Bu X', $result->bubbles[0]->speakerLabel);
        $this->assertSame('isi pesan', $result->bubbles[0]->body);

        $withDash = $this->parser->parse('16/12/20 20.43 - Bu X: isi pesan', $ctx);

        $this->assertSame('2020-12-16 13:43:00', $withDash->bubbles[0]->sentAt->format('Y-m-d H:i:s'));
        $this->assertSame('Bu X', $withDash->bubbles[0]->speakerLabel);

        $fourDigitYear = $this->parser->parse('16/12/2020 20.43 - Bu X: halo', $ctx);

        $this->assertSame('2020-12-16 13:43:00', $fourDigitYear->bubbles[0]->sentAt->format('Y-m-d H:i:s'));
    }

    public function test_iphone_format_with_year_seconds_and_meridiem(): void
    {
        $ctx = new HeaderContext(receivedAt: Wib::parse('2026-12-24 08:00:00'));

        $withSeconds = $this->parser->parse('[16/12/2026, 20.43.05] Bu X: isi', $ctx);

        $this->assertSame(ParsedConversation::DATE_ORDER_DMY, $withSeconds->dateOrder);
        $this->assertSame('2026-12-16 13:43:05', $withSeconds->bubbles[0]->sentAt->format('Y-m-d H:i:s'));

        $pm = $this->parser->parse('[16/12/2026, 8.43 PM] Bu X: isi', $ctx);

        $this->assertSame('2026-12-16 13:43:00', $pm->bubbles[0]->sentAt->format('Y-m-d H:i:s'));

        $narrowNoBreak = $this->parser->parse("[16/12/2026, 8.43\u{202F}PM] Bu X: isi", $ctx);

        $this->assertSame('2026-12-16 13:43:00', $narrowNoBreak->bubbles[0]->sentAt->format('Y-m-d H:i:s'));

        $midnight = $this->parser->parse('[12/16/2026, 12.00 AM] Bu X: tengah malam', $ctx);

        $this->assertSame(ParsedConversation::DATE_ORDER_MDY, $midnight->dateOrder);
        $this->assertSame('2026-12-15 17:00:00', $midnight->bubbles[0]->sentAt->format('Y-m-d H:i:s'));

        $noon = $this->parser->parse('[12/16/2026, 12.00 PM] Bu X: siang', $ctx);

        $this->assertSame('2026-12-16 05:00:00', $noon->bubbles[0]->sentAt->format('Y-m-d H:i:s'));
    }

    public function test_invisible_direction_marks_are_removed(): void
    {
        $ctx = new HeaderContext(receivedAt: Wib::parse('2026-12-24 08:00:00'));

        $result = $this->parser->parse("\u{200F}[12/16, 20:43]\u{200E} Bu X: isi\u{200F}", $ctx);

        $this->assertTrue($result->hasHeader);
        $this->assertSame('Bu X', $result->bubbles[0]->speakerLabel);
        $this->assertSame('isi', $result->bubbles[0]->body);
    }

    public function test_label_with_emoji_and_colons_in_body_are_preserved(): void
    {
        $ctx = new HeaderContext(receivedAt: Wib::parse('2026-12-24 08:00:00'));

        $result = $this->parser->parse(
            '[12/16, 20:43] Bu X 👩‍🎓 S.Pd: Jam 10:30 di rumah: bawa obeng',
            $ctx,
        );

        $this->assertSame('Bu X 👩‍🎓 S.Pd', $result->bubbles[0]->speakerLabel);
        $this->assertSame('Jam 10:30 di rumah: bawa obeng', $result->bubbles[0]->body);
    }

    public function test_header_with_empty_body_attaches_continuation_line(): void
    {
        $ctx = new HeaderContext(receivedAt: Wib::parse('2026-12-24 08:00:00'));

        $result = $this->parser->parse("[12/16, 20:43] Bu X:\nlanjutan pesan", $ctx);

        $this->assertCount(1, $result->bubbles);
        $this->assertSame('lanjutan pesan', $result->bubbles[0]->body);
    }

    public function test_invalid_date_throws_header_parse_exception_with_line_index(): void
    {
        $ctx = new HeaderContext(receivedAt: Wib::parse('2026-12-24 08:00:00'));

        try {
            $this->parser->parse('[31/02, 10:00] Bu X: halo', $ctx);
            $this->fail('Tanggal 31/02 seharusnya melempar HeaderParseException.');
        } catch (HeaderParseException $exception) {
            $this->assertSame(0, $exception->lineIndex);
            $this->assertStringContainsString('Baris ke-1', $exception->getMessage());
        }

        try {
            $this->parser->parse("[12/16, 20:43] Bu X: halo\n[02/31, 10:00] Bu X: salah", $ctx);
            $this->fail('Tanggal 02/31 seharusnya melempar HeaderParseException.');
        } catch (HeaderParseException $exception) {
            $this->assertSame(1, $exception->lineIndex);
            $this->assertStringContainsString('Baris ke-2', $exception->getMessage());
        }
    }

    public function test_invalid_time_throws_header_parse_exception(): void
    {
        $ctx = new HeaderContext(receivedAt: Wib::parse('2026-12-24 08:00:00'));

        foreach (['[12/16, 25:00] Bu X: halo', '[12/16, 13:00 PM] Bu X: halo', '[12/16, 10:61] Bu X: halo'] as $raw) {
            try {
                $this->parser->parse($raw, $ctx);
                $this->fail("Jam tidak valid seharusnya ditolak: {$raw}");
            } catch (HeaderParseException $exception) {
                $this->assertSame(0, $exception->lineIndex);
            }
        }
    }

    public function test_conflicting_date_order_evidence_throws(): void
    {
        $ctx = new HeaderContext(receivedAt: Wib::parse('2026-12-24 08:00:00'));

        try {
            $this->parser->parse(
                "[12/16, 20:43] Bu X: halo\n[13/12, 20:43] Bu X: halo",
                $ctx,
            );
            $this->fail('Bukti urutan tanggal yang bertentangan seharusnya ditolak.');
        } catch (HeaderParseException $exception) {
            $this->assertSame(1, $exception->lineIndex);
        }
    }

    public function test_header_context_normalizes_received_at_to_wib_and_rejects_invalid_phone_order(): void
    {
        $ctx = new HeaderContext(
            receivedAt: CarbonImmutable::parse('2026-12-24 01:00:00', 'UTC'),
            technicianNames: ['', '  Pak Andi  '],
            phoneDateOrder: 'DMY',
        );

        $this->assertSame('Asia/Jakarta', $ctx->receivedAt->timezoneName);
        $this->assertSame('2026-12-24 08:00:00', $ctx->receivedAt->format('Y-m-d H:i:s'));
        $this->assertSame(['Pak Andi'], $ctx->technicianNames);
        $this->assertSame('dmy', $ctx->phoneDateOrder);

        $this->expectException(InvalidArgumentException::class);

        new HeaderContext(receivedAt: Wib::parse('2026-12-24 08:00:00'), phoneDateOrder: 'ymd');
    }
}
