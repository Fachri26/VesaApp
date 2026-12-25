<?php

namespace App\Exceptions\Payments;

use RuntimeException;

class OverpaymentException extends RuntimeException
{
    public function __construct(
        public readonly int $sisa,
        public readonly int $kelebihan,
        string $message = '',
    ) {
        parent::__construct(
            $message !== ''
                ? $message
                : sprintf(
                    'Pembayaran melebihi sisa tagihan sebesar Rp %s. Catat sebagai kelebihan bayar?',
                    number_format($kelebihan, 0, ',', '.'),
                )
        );
    }
}
