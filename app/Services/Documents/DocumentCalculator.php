<?php

namespace App\Services\Documents;

use InvalidArgumentException;
use OverflowException;

final class DocumentCalculator
{
    private const QTY_SCALE = 3;

    private const TAX_SCALE = 2;

    /**
     * @param  array<int, array{qty: int|string, unit_price: int}>  $items
     */
    public function calculate(array $items, int $discount, string $taxPercent): DocumentTotals
    {
        if ($discount < 0) {
            throw new InvalidArgumentException('Diskon tidak boleh negatif.');
        }

        Money::assertAmount($discount);

        $taxPercentScaled = Money::parseScaled($taxPercent, self::TAX_SCALE);

        if ($taxPercentScaled < 0) {
            throw new InvalidArgumentException('Persentase pajak tidak boleh negatif.');
        }

        $lineAmounts = [];
        $exactMilli = 0;

        foreach ($items as $index => $item) {
            if (! is_array($item) || ! array_key_exists('qty', $item) || ! array_key_exists('unit_price', $item)) {
                throw new InvalidArgumentException("Baris {$index} harus memiliki qty dan unit_price.");
            }

            $qty = $item['qty'];

            if (is_float($qty)) {
                throw new InvalidArgumentException('qty harus dikirim sebagai teks desimal atau bilangan bulat, bukan float.');
            }

            if (! is_int($qty) && ! is_string($qty)) {
                throw new InvalidArgumentException('qty harus berupa teks desimal atau bilangan bulat.');
            }

            $qtyScaled = Money::parseScaled((string) $qty, self::QTY_SCALE);

            if ($qtyScaled <= 0) {
                throw new InvalidArgumentException('qty harus lebih besar dari 0.');
            }

            $unitPrice = $item['unit_price'];

            if (! is_int($unitPrice) || $unitPrice < 0) {
                throw new InvalidArgumentException('unit_price harus berupa rupiah bulat tidak negatif.');
            }

            Money::assertAmount($unitPrice);

            if ($unitPrice !== 0 && $qtyScaled > intdiv(PHP_INT_MAX, $unitPrice)) {
                throw new OverflowException('Hasil kali qty dan harga satuan melebihi batas aman.');
            }

            $lineScaled = $qtyScaled * $unitPrice;
            $lineAmounts[] = ['amount' => Money::roundHalfUpScaled($lineScaled, self::QTY_SCALE)];

            if ($exactMilli > PHP_INT_MAX - $lineScaled) {
                throw new OverflowException('Subtotal melebihi batas aman.');
            }

            $exactMilli += $lineScaled;
        }

        $subtotal = Money::roundHalfUpScaled($exactMilli, self::QTY_SCALE);
        Money::assertAmount($subtotal);

        if ($discount > $subtotal) {
            throw new InvalidArgumentException('Diskon tidak boleh melebihi subtotal.');
        }

        $netMilli = $exactMilli - ($discount * (10 ** self::QTY_SCALE));

        if ($netMilli < 0) {
            $netMilli = 0;
        }

        // tax = roundHalfUp(net_exact * tax_percent / 100); netMilli dalam 1/1000 rupiah,
        // taxPercentScaled dalam 1/100 persen.
        $taxDenominator = (10 ** self::QTY_SCALE) * 100 * (10 ** self::TAX_SCALE);

        if ($taxPercentScaled !== 0 && $netMilli > intdiv(PHP_INT_MAX, $taxPercentScaled)) {
            throw new OverflowException('Pajak melebihi batas aman.');
        }

        $tax = Money::roundHalfUp($netMilli * $taxPercentScaled, $taxDenominator);

        // total = roundHalfUp(net_exact + tax_exact)
        $totalDenominator = $taxDenominator;
        $baseMultiplier = (10 ** self::TAX_SCALE) * 100;
        $totalMultiplier = $baseMultiplier + $taxPercentScaled;

        if ($netMilli !== 0 && $totalMultiplier > intdiv(PHP_INT_MAX, $netMilli)) {
            throw new OverflowException('Total melebihi batas aman.');
        }

        $total = Money::roundHalfUp($netMilli * $totalMultiplier, $totalDenominator);
        Money::assertAmount($tax);
        Money::assertAmount($total);

        $displayedLineSum = 0;

        foreach ($lineAmounts as $line) {
            $displayedLineSum = Money::add($displayedLineSum, $line['amount']);
        }

        return new DocumentTotals(
            lines: $lineAmounts,
            subtotal: $subtotal,
            discount: $discount,
            tax: $tax,
            total: $total,
            roundingDelta: $subtotal - $displayedLineSum,
        );
    }
}
