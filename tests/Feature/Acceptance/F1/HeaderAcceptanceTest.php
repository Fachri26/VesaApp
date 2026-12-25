<?php

namespace Tests\Feature\Acceptance\F1;

use App\Services\Parser\Header\ConversationHeaderParser;
use App\Services\Parser\Header\HeaderContext;
use App\Services\Parser\Header\MessageBubble;
use App\Services\Parser\Header\ParsedConversation;
use App\Support\Wib;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('acceptance-f1')]
class HeaderAcceptanceTest extends TestCase
{
    public function test_whatsapp_header_month_day_without_year_parses_correctly(): void
    {
        $result = (new ConversationHeaderParser)->parse(
            '[12/16, 20:43] Bu Contoh: Laptop tidak bisa menyala, minta dicek besok ya.',
            new HeaderContext(receivedAt: Wib::parse('2026-12-24 08:00:00')),
        );

        $this->assertTrue($result->hasHeader);
        $this->assertSame(ParsedConversation::DATE_ORDER_MDY, $result->dateOrder);
        $this->assertCount(1, $result->bubbles);
        $this->assertSame('Bu Contoh', $result->bubbles[0]->speakerLabel);
        $this->assertSame(MessageBubble::ROLE_KLIEN, $result->bubbles[0]->speakerRole);
        $this->assertSame('2026-12-16 13:43:00', $result->bubbles[0]->sentAt->format('Y-m-d H:i:s'));
        $this->assertSame('UTC', $result->bubbles[0]->sentAt->timezoneName);
        $this->assertSame('2026-12-16 20:43:00', Wib::fromUtc($result->bubbles[0]->sentAt)->format('Y-m-d H:i:s'));
    }

    public function test_day_first_evidence_and_phone_order_resolve_ambiguous_dates(): void
    {
        $parser = new ConversationHeaderParser;
        $receivedAt = Wib::parse('2026-12-24 08:00:00');

        $dayFirst = $parser->parse('[13/12, 09:30] Bu Contoh: halo', new HeaderContext($receivedAt));
        $this->assertSame(ParsedConversation::DATE_ORDER_DMY, $dayFirst->dateOrder);
        $this->assertSame('2026-12-13 02:30:00', $dayFirst->bubbles[0]->sentAt->format('Y-m-d H:i:s'));

        $ambiguous = $parser->parse('[01/02, 09:00] Bu Contoh: halo', new HeaderContext($receivedAt));
        $this->assertContains(ParsedConversation::AMBIGUITY_DATE_ORDER, $ambiguous->ambiguities);

        $mdy = $parser->parse('[01/02, 09:00] Bu Contoh: halo', new HeaderContext($receivedAt, phoneDateOrder: 'mdy'));
        $this->assertSame(ParsedConversation::DATE_ORDER_MDY, $mdy->dateOrder);
        $this->assertSame('2027-01-02 02:00:00', $mdy->bubbles[0]->sentAt->format('Y-m-d H:i:s'));

        $dmy = $parser->parse('[01/02, 09:00] Bu Contoh: halo', new HeaderContext($receivedAt, phoneDateOrder: 'dmy'));
        $this->assertSame(ParsedConversation::DATE_ORDER_DMY, $dmy->dateOrder);
        $this->assertSame('2027-02-01 02:00:00', $dmy->bubbles[0]->sentAt->format('Y-m-d H:i:s'));
    }

    public function test_year_rollover_uses_received_date_in_wib(): void
    {
        $parser = new ConversationHeaderParser;

        $decemberPaste = $parser->parse(
            '[12/30, 09:15] Bu Contoh: halo',
            new HeaderContext(Wib::parse('2027-01-02 08:00:00')),
        );
        $this->assertSame(ParsedConversation::DATE_ORDER_MDY, $decemberPaste->dateOrder);
        $this->assertSame('2026-12-30 02:15:00', $decemberPaste->bubbles[0]->sentAt->format('Y-m-d H:i:s'));

        $januaryPaste = $parser->parse(
            '[01/02, 08:00] Bu Contoh: halo',
            new HeaderContext(Wib::parse('2026-12-31 23:00:00'), phoneDateOrder: 'mdy'),
        );
        $this->assertSame('2027-01-02 01:00:00', $januaryPaste->bubbles[0]->sentAt->format('Y-m-d H:i:s'));
    }

    public function test_real_device_fixtures_parse_roles_and_times(): void
    {
        $parser = new ConversationHeaderParser;

        $firstUtc = [
            'iphone_2026-12-16.txt' => '2026-12-16 13:43:05',
            'android_2026-12-16.txt' => '2026-12-16 13:43:00',
        ];

        foreach ($firstUtc as $file => $expectedFirst) {
            $raw = (string) file_get_contents(base_path('tests/Fixtures/parser/real/'.$file));
            $result = $parser->parse($raw, new HeaderContext(
                receivedAt: Wib::parse('2026-12-24 08:00:00'),
                technicianNames: ['Pak Teknisi Fiktif'],
                phoneDateOrder: 'dmy',
            ));

            $this->assertTrue($result->hasHeader, $file);
            $this->assertCount(2, $result->bubbles, $file);
            $this->assertSame(MessageBubble::ROLE_TEKNISI, $result->bubbles[0]->speakerRole, $file);
            $this->assertSame(MessageBubble::ROLE_KLIEN, $result->bubbles[1]->speakerRole, $file);
            $this->assertSame($expectedFirst, $result->bubbles[0]->sentAt->format('Y-m-d H:i:s'), $file);
        }
    }
}
