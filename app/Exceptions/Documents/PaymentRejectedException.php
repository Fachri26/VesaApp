<?php

namespace App\Exceptions\Documents;

use RuntimeException;

class PaymentRejectedException extends RuntimeException
{
    public function __construct(string $message = 'Pembayaran ditolak.')
    {
        parent::__construct($message);
    }
}
