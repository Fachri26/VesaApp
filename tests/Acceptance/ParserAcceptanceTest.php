<?php

namespace Tests\Acceptance;

use App\Services\Parser\Decision\Decision;
use App\Services\Parser\Header\ConversationHeaderParser;
use App\Services\Parser\Header\HeaderContext;
use App\Services\Parser\Header\MessageBubble;
use App\Services\Parser\Header\ParsedConversation;
use App\Support\Wib;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Group;
use Tests\Acceptance\Support\AcceptanceTestCase;

#[Group('acceptance')]
class ParserAcceptanceTest extends AcceptanceTestCase
{
    public function test_prayer_times_and_setengah_2_are_resolved_to_wib(): void
    {
        $raw = '[22/12, 09:00] Teknisi: Rabu, abis ashar saya ke rumah Bu Contoh, servis laptop';
        $ashar = $this->decide($raw, [
            $this->aiEntry('jadwal', [
                'klien' => ['nama_mentah' => 'Bu Contoh'],
                'tanggal' => ['teks' => 'Rabu', 'bubble_index' => 0],
                'waktu' => ['penanda_salat' => 'ashar', 'keterangan' => 'setelah', 'bubble_index' => 0],
                'masalah' => 'servis laptop',
                'pekerjaan' => 'laptop_komputer',
            ]),
        ], '2026-12-22 09:00:00')['decision'];

        $this->assertSame(Decision::OUTCOME_SIMPAN_LANGSUNG, $ashar->outcome);
        $this->assertSame('2026-12-23', $ashar->entryDraft['tanggal_wib']);
        $this->assertSame('2026-12-23 08:51:00', $ashar->entryDraft['starts_at']);

        $zuhurThenAsharRaw = "[22/12, 09:00] Teknisi: Rabu, abis zuhur saya ke rumah Bu Contoh, servis laptop\n[22/12, 09:01] Teknisi: eh abis ashar aja";
        $zuhur = $this->decide($zuhurThenAsharRaw, [
            $this->aiEntry('jadwal', [
                'klien' => ['nama_mentah' => 'Bu Contoh'],
                'tanggal' => ['teks' => 'Rabu', 'bubble_index' => 0],
                'waktu' => ['penanda_salat' => 'zuhur', 'keterangan' => 'setelah', 'bubble_index' => 0],
                'masalah' => 'servis laptop',
                'pekerjaan' => 'laptop_komputer',
            ]),
        ], '2026-12-22 09:00:00')['decision'];
        $this->assertSame('2026-12-23 05:24:00', $zuhur->entryDraft['starts_at']);

        $asharAfterRevision = $this->decide($zuhurThenAsharRaw, [
            $this->aiEntry('jadwal', [
                'klien' => ['nama_mentah' => 'Bu Contoh'],
                'tanggal' => ['teks' => 'Rabu', 'bubble_index' => 0],
                'waktu' => ['penanda_salat' => 'ashar', 'keterangan' => 'setelah', 'bubble_index' => 1],
                'masalah' => 'servis laptop',
                'pekerjaan' => 'laptop_komputer',
            ]),
        ], '2026-12-22 09:00:00')['decision'];
        $this->assertSame('2026-12-23 08:51:00', $asharAfterRevision->entryDraft['starts_at']);

        $setengahDua = $this->decide('[22/12, 09:00] Teknisi: besok setengah 2 servis laptop Bu Contoh', [
            $this->aiEntry('jadwal', [
                'klien' => ['nama_mentah' => 'Bu Contoh'],
                'tanggal' => ['teks' => 'besok', 'bubble_index' => 0],
                'waktu' => ['teks' => 'setengah 2', 'bubble_index' => 0],
                'masalah' => 'servis laptop',
                'pekerjaan' => 'laptop_komputer',
            ]),
        ], '2026-12-22 09:00:00')['decision'];

        $this->assertSame(Decision::OUTCOME_SIMPAN_LANGSUNG, $setengahDua->outcome);
        $this->assertSame('2026-12-23 06:30:00', $setengahDua->entryDraft['starts_at']);
        $this->assertSame('13.30', Wib::fromUtc(CarbonImmutable::parse($setengahDua->entryDraft['starts_at'], 'UTC'))->format('H.i'));
    }

    public function test_250rb_and_1_5jt_are_integers_and_siang_is_tentative(): void
    {
        $ram = $this->decide('[23/12, 10:00] Teknisi: beli ram 250rb buat Bu Contoh', [
            $this->aiEntry('pengeluaran', [
                'klien' => ['nama_mentah' => 'Bu Contoh'],
                'nominal' => ['teks' => '250rb', 'bubble_index' => 0],
                'kategori' => 'sparepart',
                'nama_barang' => 'ram',
            ]),
        ], '2026-12-23 10:00:00')['decision'];

        $this->assertSame(250_000, $ram->entryDraft['amount']);
        $this->assertIsInt($ram->entryDraft['amount']);

        $keyboard = $this->decide('[23/12, 10:00] Teknisi: beli keyboard 1,5jt buat Pak Andi', [
            $this->aiEntry('pengeluaran', [
                'klien' => ['nama_mentah' => 'Pak Andi'],
                'nominal' => ['teks' => '1,5jt', 'bubble_index' => 0],
                'kategori' => 'sparepart',
                'nama_barang' => 'keyboard',
            ]),
        ], '2026-12-23 10:00:00')['decision'];

        $this->assertSame(1_500_000, $keyboard->entryDraft['amount']);
        $this->assertContains('di_atas_ambang', $keyboard->reasons);

        $siang = $this->decide('[22/12, 09:00] Teknisi: besok siang servis listrik Bu Contoh', [
            $this->aiEntry('jadwal', [
                'klien' => ['nama_mentah' => 'Bu Contoh'],
                'tanggal' => ['teks' => 'besok', 'bubble_index' => 0],
                'waktu' => ['teks' => 'siang', 'bubble_index' => 0],
                'masalah' => 'servis listrik',
                'pekerjaan' => 'listrik_jaringan',
            ]),
        ], '2026-12-22 09:00:00')['decision'];

        $this->assertSame('tentatif', $siang->entryDraft['status']);
        $this->assertFalse($siang->entryDraft['time_exact']);
        $this->assertTrue($siang->entryDraft['tentative']);
        $this->assertSame('2026-12-23 04:00:00', $siang->entryDraft['starts_at']);
        $this->assertSame('2026-12-23 08:00:00', $siang->entryDraft['window_end']);
    }

    public function test_small_talk_and_no_agreement_create_no_entry(): void
    {
        $smallTalk = $this->decide('[22/12, 09:00] Teknisi: halo, makasih ya infonya', [
            $this->aiEntry('tidak_ada'),
        ], '2026-12-22 09:00:00')['decision'];

        $this->assertSame(Decision::OUTCOME_TIDAK_ADA, $smallTalk->outcome);
        $this->assertNull($smallTalk->entryDraft);
        $this->assertSame('tidak ada jadwal atau pengeluaran yang terdeteksi', $smallTalk->message);

        $noAgreement = $this->decide('[22/12, 09:00] Teknisi: jadwal servis laptop belum jadi', [
            $this->aiEntry('batal'),
        ], '2026-12-22 09:00:00')['decision'];

        $this->assertSame(Decision::OUTCOME_BELUM_SEPAKAT, $noAgreement->outcome);
        $this->assertNull($noAgreement->entryDraft);
        $this->assertStringContainsString('belum sepakat', (string) $noAgreement->message);
        $this->assertDatabaseCount('schedules', 0);
        $this->assertDatabaseCount('expenses', 0);
    }

    public function test_header_formats_are_parsed_across_whatsapp_devices(): void
    {
        $parser = new ConversationHeaderParser;
        $receivedAt = Wib::parse('2026-12-24 08:00:00');

        $mdy = $parser->parse('[12/16, 20:43] Bu Contoh: Laptop tidak bisa menyala', new HeaderContext($receivedAt));
        $this->assertTrue($mdy->hasHeader);
        $this->assertSame(ParsedConversation::DATE_ORDER_MDY, $mdy->dateOrder);
        $this->assertSame('2026-12-16 13:43:00', $mdy->bubbles[0]->sentAt->format('Y-m-d H:i:s'));

        $dmy = $parser->parse('[13/12, 09:30] Bu Contoh: halo', new HeaderContext($receivedAt));
        $this->assertSame(ParsedConversation::DATE_ORDER_DMY, $dmy->dateOrder);

        $ambiguous = $parser->parse('[01/02, 09:00] Bu Contoh: halo', new HeaderContext($receivedAt));
        $this->assertContains(ParsedConversation::AMBIGUITY_DATE_ORDER, $ambiguous->ambiguities);

        $phoneDmy = $parser->parse('[01/02, 09:00] Bu Contoh: halo', new HeaderContext($receivedAt, phoneDateOrder: 'dmy'));
        $this->assertSame('2027-02-01 02:00:00', $phoneDmy->bubbles[0]->sentAt->format('Y-m-d H:i:s'));

        $expected = [
            'iphone_2026-12-16.txt' => '2026-12-16 13:43:05',
            'android_2026-12-16.txt' => '2026-12-16 13:43:00',
        ];

        foreach ($expected as $file => $firstUtc) {
            $raw = (string) file_get_contents(base_path('tests/Fixtures/parser/real/'.$file));
            $result = $parser->parse($raw, new HeaderContext(
                receivedAt: $receivedAt,
                technicianNames: ['Pak Teknisi Fiktif'],
                phoneDateOrder: 'dmy',
            ));

            $this->assertTrue($result->hasHeader, $file);
            $this->assertCount(2, $result->bubbles, $file);
            $this->assertSame(MessageBubble::ROLE_TEKNISI, $result->bubbles[0]->speakerRole, $file);
            $this->assertSame(MessageBubble::ROLE_KLIEN, $result->bubbles[1]->speakerRole, $file);
            $this->assertSame($firstUtc, $result->bubbles[0]->sentAt->format('Y-m-d H:i:s'), $file);
        }
    }
}
