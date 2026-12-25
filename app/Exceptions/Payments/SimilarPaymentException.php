<?php

namespace App\Exceptions\Payments;

use RuntimeException;

class SimilarPaymentException extends RuntimeException
{
    /**
     * @param  list<array<string, mixed>>  $candidates
     */
    public function __construct(
        public readonly array $candidates = [],
        string $message = '',
    ) {
        parent::__construct(
            $message !== ''
                ? $message
                : 'Pembayaran mirip sudah tercatat dalam 24 jam terakhir. Periksa kembali sebelum menyimpan.'
        );
    }
}
