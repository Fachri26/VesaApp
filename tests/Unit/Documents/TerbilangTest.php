<?php

namespace Tests\Unit\Documents;

use App\Services\Documents\Terbilang;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TerbilangTest extends TestCase
{
    /**
     * @return array<string, array{0: int, 1: string}>
     */
    public static function cases(): array
    {
        return [
            'nol' => [0, 'nol'],
            'satu' => [1, 'Satu'],
            'dua' => [2, 'Dua'],
            'sembilan' => [9, 'Sembilan'],
            'sepuluh' => [10, 'Sepuluh'],
            'sebelas' => [11, 'Sebelas'],
            'dua belas' => [12, 'Dua belas'],
            'sembilan belas' => [19, 'Sembilan belas'],
            'dua puluh' => [20, 'Dua puluh'],
            'dua puluh satu' => [21, 'Dua puluh satu'],
            'sembilan puluh sembilan' => [99, 'Sembilan puluh sembilan'],
            'seratus' => [100, 'Seratus'],
            'seratus satu' => [101, 'Seratus satu'],
            'seratus sebelas' => [111, 'Seratus sebelas'],
            'dua ratus' => [200, 'Dua ratus'],
            'sembilan ratus sembilan puluh sembilan' => [999, 'Sembilan ratus sembilan puluh sembilan'],
            'seribu' => [1000, 'Seribu'],
            'seribu satu' => [1001, 'Seribu satu'],
            'seribu seratus' => [1100, 'Seribu seratus'],
            'dua ribu' => [2000, 'Dua ribu'],
            'sepuluh ribu' => [10_000, 'Sepuluh ribu'],
            'seratus ribu' => [100_000, 'Seratus ribu'],
            'dua ratus lima puluh ribu' => [250_000, 'Dua ratus lima puluh ribu'],
            'lima ratus tujuh puluh lima ribu' => [575_000, 'Lima ratus tujuh puluh lima ribu'],
            'satu juta' => [1_000_000, 'Satu juta'],
            'satu juta seribu' => [1_001_000, 'Satu juta seribu'],
            'satu juta lima puluh ribu' => [1_050_000, 'Satu juta lima puluh ribu'],
            'satu juta seratus ribu' => [1_100_000, 'Satu juta seratus ribu'],
            'satu miliar' => [1_000_000_000, 'Satu miliar'],
            'satu triliun' => [1_000_000_000_000, 'Satu triliun'],
            'maksimum' => [
                999_999_999_999_999,
                'Sembilan ratus sembilan puluh sembilan triliun sembilan ratus sembilan puluh sembilan miliar '
                .'sembilan ratus sembilan puluh sembilan juta sembilan ratus sembilan puluh sembilan ribu '
                .'sembilan ratus sembilan puluh sembilan',
            ],
        ];
    }

    #[DataProvider('cases')]
    public function test_terbilang(int $amount, string $expected): void
    {
        $this->assertSame($expected, (new Terbilang)->toWords($amount));
    }

    public function test_to_rupiah(): void
    {
        $terbilang = new Terbilang;

        $this->assertSame('Tiga ratus tujuh puluh lima ribu rupiah', $terbilang->toRupiah(375_000));
        $this->assertSame('nol rupiah', $terbilang->toRupiah(0));
    }

    public function test_nominal_negatif_ditolak(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new Terbilang)->toWords(-1);
    }

    public function test_nominal_di_atas_batas_ditolak(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new Terbilang)->toWords(1_000_000_000_000_000);
    }
}
