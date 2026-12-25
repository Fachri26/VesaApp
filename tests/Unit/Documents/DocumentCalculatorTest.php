<?php

namespace Tests\Unit\Documents;

use App\Services\Documents\DocumentCalculator;
use App\Services\Documents\Money;
use InvalidArgumentException;
use OverflowException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DocumentCalculatorTest extends TestCase
{
    public function test_contoh_invoice_tiga_baris_diskon(): void
    {
        $totals = (new DocumentCalculator)->calculate([
            ['qty' => '1', 'unit_price' => 225_000],
            ['qty' => '1', 'unit_price' => 350_000],
            ['qty' => '1', 'unit_price' => 25_000],
        ], 25_000, '0');

        $this->assertSame([
            ['amount' => 225_000],
            ['amount' => 350_000],
            ['amount' => 25_000],
        ], $totals->lines);
        $this->assertSame(600_000, $totals->subtotal);
        $this->assertSame(25_000, $totals->discount);
        $this->assertSame(0, $totals->tax);
        $this->assertSame(575_000, $totals->total);
        $this->assertSame(0, $totals->roundingDelta);
    }

    public function test_qty_pecahan_dibulatkan_half_up(): void
    {
        $totals = (new DocumentCalculator)->calculate([
            ['qty' => '1.5', 'unit_price' => 333],
        ], 0, '0');

        $this->assertSame([['amount' => 500]], $totals->lines);
        $this->assertSame(500, $totals->subtotal);
        $this->assertSame(500, $totals->total);
        $this->assertSame(0, $totals->roundingDelta);
    }

    /**
     * @return array<string, array{0: string, 1: int, 2: int}>
     */
    public static function halfUpProvider(): array
    {
        return [
            'tepat setengah naik' => ['0.5', 1, 1],
            'di bawah setengah turun' => ['0.4', 1, 0],
            'tepat setengah pada 166.5' => ['0.5', 333, 167],
            'dua desimal' => ['2.25', 1000, 2250],
            'tiga desimal' => ['1.125', 1000, 1125],
            'nol koma lima pada ratusan' => ['0.5', 333, 167],
            'sembilan ratus sembilan puluh sembilan koma lima' => ['1', 0, 0],
        ];
    }

    #[DataProvider('halfUpProvider')]
    public function test_pembulatan_baris(string $qty, int $unitPrice, int $expected): void
    {
        $totals = (new DocumentCalculator)->calculate([
            ['qty' => $qty, 'unit_price' => $unitPrice],
        ], 0, '0');

        $this->assertSame($expected, $totals->lines[0]['amount']);
        $this->assertSame($expected, $totals->total);
    }

    public function test_selisih_pembulatan_dicatat(): void
    {
        $totals = (new DocumentCalculator)->calculate([
            ['qty' => '1.5', 'unit_price' => 333],
            ['qty' => '1.5', 'unit_price' => 333],
        ], 0, '0');

        $this->assertSame([['amount' => 500], ['amount' => 500]], $totals->lines);
        $this->assertSame(999, $totals->subtotal);
        $this->assertSame(999, $totals->total);
        $this->assertSame(-1, $totals->roundingDelta);
    }

    public function test_pajak_dan_total_memakai_eksak(): void
    {
        $calculator = new DocumentCalculator;

        $sebelas = $calculator->calculate([
            ['qty' => '1', 'unit_price' => 100_000],
        ], 0, '11');

        $this->assertSame(11_000, $sebelas->tax);
        $this->assertSame(111_000, $sebelas->total);

        $setengah = $calculator->calculate([
            ['qty' => '1', 'unit_price' => 100_000],
        ], 0, '11.5');

        $this->assertSame(11_500, $setengah->tax);
        $this->assertSame(111_500, $setengah->total);

        $pembulatan = $calculator->calculate([
            ['qty' => '1', 'unit_price' => 100],
        ], 0, '2.5');

        $this->assertSame(3, $pembulatan->tax);
        $this->assertSame(103, $pembulatan->total);

        $denganDiskon = $calculator->calculate([
            ['qty' => '1', 'unit_price' => 100_000],
        ], 20_000, '10');

        $this->assertSame(8_000, $denganDiskon->tax);
        $this->assertSame(88_000, $denganDiskon->total);
    }

    public function test_diskon_sama_dengan_subtotal_menghasilkan_total_nol(): void
    {
        $totals = (new DocumentCalculator)->calculate([
            ['qty' => '1', 'unit_price' => 100_000],
        ], 100_000, '0');

        $this->assertSame(0, $totals->total);
        $this->assertSame(0, $totals->tax);
    }

    public function test_daftar_item_kosong_menghasilkan_nol(): void
    {
        $totals = (new DocumentCalculator)->calculate([], 0, '0');

        $this->assertSame([], $totals->lines);
        $this->assertSame(0, $totals->subtotal);
        $this->assertSame(0, $totals->total);
    }

    public function test_diskon_melebihi_subtotal_ditolak(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new DocumentCalculator)->calculate([
            ['qty' => '1', 'unit_price' => 100_000],
        ], 100_001, '0');
    }

    /**
     * @return array<string, array{0: array<int, array<string, mixed>>, 1: int, 2: string}>
     */
    public static function invalidInputProvider(): array
    {
        return [
            'qty nol' => [[['qty' => '0', 'unit_price' => 1000]], 0, '0'],
            'qty negatif' => [[['qty' => '-1', 'unit_price' => 1000]], 0, '0'],
            'qty empat desimal' => [[['qty' => '1.2345', 'unit_price' => 1000]], 0, '0'],
            'qty bukan angka' => [[['qty' => 'satu', 'unit_price' => 1000]], 0, '0'],
            'qty float' => [[['qty' => 1.5, 'unit_price' => 1000]], 0, '0'],
            'harga negatif' => [[['qty' => '1', 'unit_price' => -1]], 0, '0'],
            'harga float' => [[['qty' => '1', 'unit_price' => 1000.5]], 0, '0'],
            'diskon negatif' => [[['qty' => '1', 'unit_price' => 1000]], -1, '0'],
            'pajak negatif' => [[['qty' => '1', 'unit_price' => 1000]], 0, '-1'],
            'pajak tiga desimal' => [[['qty' => '1', 'unit_price' => 1000]], 0, '1.125'],
            'pajak bukan angka' => [[['qty' => '1', 'unit_price' => 1000]], 0, 'ppn'],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     */
    #[DataProvider('invalidInputProvider')]
    public function test_masukan_tidak_valid_ditolak(array $items, int $discount, string $taxPercent): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new DocumentCalculator)->calculate($items, $discount, $taxPercent);
    }

    public function test_nominal_di_atas_batas_aman_ditolak(): void
    {
        $this->expectException(OverflowException::class);

        (new DocumentCalculator)->calculate([
            ['qty' => '1', 'unit_price' => Money::MAX_SAFE + 1],
        ], 0, '0');
    }

    public function test_helper_money(): void
    {
        $this->assertSame(575_000, Money::add(350_000, 225_000));
        $this->assertSame(125_000, Money::sub(350_000, 225_000));
        $this->assertSame(1500, Money::parseScaled('1.5', 3));
        $this->assertSame(1_000_000, Money::parseScaled('1000', 3));
        $this->assertSame(-2500, Money::parseScaled('-2.5', 3));
        $this->assertSame(500, Money::roundHalfUpScaled(499_500, 3));
        $this->assertSame(499, Money::roundHalfUpScaled(499_499, 3));
        $this->assertSame(-500, Money::roundHalfUp(-499_500, 1000));
        $this->assertSame([1500 * 333, 1000], Money::multiplyScaledToRational(1500, 333, 3));
    }

    public function test_money_parse_scaled_menolak_desimal_berlebih(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Money::parseScaled('1.2345', 3);
    }
}
