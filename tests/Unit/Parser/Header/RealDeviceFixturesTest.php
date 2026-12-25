<?php

namespace Tests\Unit\Parser\Header;

use App\Services\Parser\Header\ConversationHeaderParser;
use App\Services\Parser\Header\HeaderContext;
use App\Services\Parser\Header\MessageBubble;
use App\Support\Wib;
use PHPUnit\Framework\TestCase;

class RealDeviceFixturesTest extends TestCase
{
    public function test_android_fixture_is_parsed_with_technician_and_client_roles(): void
    {
        $raw = file_get_contents(dirname(__DIR__, 3).'/Fixtures/parser/real/android_2026-12-16.txt');
        $this->assertIsString($raw);

        $result = (new ConversationHeaderParser)->parse($raw, new HeaderContext(
            receivedAt: Wib::parse('2026-12-24 08:00:00'),
            technicianNames: ['Pak Teknisi Fiktif'],
            phoneDateOrder: 'dmy',
        ));

        $this->assertTrue($result->hasHeader);
        $this->assertCount(2, $result->bubbles);
        $this->assertSame(MessageBubble::ROLE_TEKNISI, $result->bubbles[0]->speakerRole);
        $this->assertSame(MessageBubble::ROLE_KLIEN, $result->bubbles[1]->speakerRole);
        $this->assertSame('2026-12-16 20:43:00', Wib::fromUtc($result->bubbles[0]->sentAt)->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-16 20:45:00', Wib::fromUtc($result->bubbles[1]->sentAt)->format('Y-m-d H:i:s'));
    }

    public function test_iphone_fixture_is_parsed_with_seconds_and_day_first_date(): void
    {
        $raw = file_get_contents(dirname(__DIR__, 3).'/Fixtures/parser/real/iphone_2026-12-16.txt');
        $this->assertIsString($raw);

        $result = (new ConversationHeaderParser)->parse($raw, new HeaderContext(
            receivedAt: Wib::parse('2026-12-24 08:00:00'),
            technicianNames: ['Pak Teknisi Fiktif'],
            phoneDateOrder: 'dmy',
        ));

        $this->assertTrue($result->hasHeader);
        $this->assertCount(2, $result->bubbles);
        $this->assertSame(MessageBubble::ROLE_TEKNISI, $result->bubbles[0]->speakerRole);
        $this->assertSame('2026-12-16 13:43:05', $result->bubbles[0]->sentAt->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-16 13:44:00', $result->bubbles[1]->sentAt->format('Y-m-d H:i:s'));
    }
}
