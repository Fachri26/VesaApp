<?php

namespace App\Services\Documents;

use App\Enums\DocumentType;
use InvalidArgumentException;

/**
 * Konstanta judul dan label dokumen cetak (keputusan B-6).
 */
final class DocumentLabels
{
    public const INVOICE_TITLE = 'INVOICE';

    public const QUOTE_TITLE = 'PENAWARAN';

    public const RECEIPT_TITLE = 'KWITANSI';

    public const ACCOUNT_NAME = 'Account Name';

    public const ACCOUNT_NUMBER = 'Nomor Rekening';

    public const BANK = 'Bank';

    public const DRAFT_WATERMARK = 'DRAFT';

    public const PAID_STAMP = 'LUNAS';

    public static function titleFor(string $type): string
    {
        return match ($type) {
            DocumentType::Invoice->value => self::INVOICE_TITLE,
            DocumentType::Quote->value => self::QUOTE_TITLE,
            DocumentType::Receipt->value => self::RECEIPT_TITLE,
            default => throw new InvalidArgumentException("Jenis dokumen tidak dikenal: {$type}."),
        };
    }
}
