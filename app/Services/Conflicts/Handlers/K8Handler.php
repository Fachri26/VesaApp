<?php

namespace App\Services\Conflicts\Handlers;

use App\Enums\ConflictKind;
use App\Models\ConflictCase;
use App\Services\Conflicts\ConflictHandler;
use App\Services\Payments\PaymentService;
use InvalidArgumentException;
use RuntimeException;

class K8Handler implements ConflictHandler
{
    public function __construct(
        private readonly PaymentService $payments,
    ) {}

    public function kind(): string
    {
        return ConflictKind::K8->value;
    }

    /**
     * @return array<string, string>
     */
    public function options(): array
    {
        return [
            'A' => 'Terima sebagai kelebihan bayar',
            'B' => 'Tolak pembayaran',
        ];
    }

    public function defaultOption(): string
    {
        return 'A';
    }

    public function apply(ConflictCase $case, string $option, string $actor): void
    {
        if ($option !== 'A') {
            return;
        }

        $proposed = is_array($case->proposed) ? $case->proposed : [];
        $invoiceId = (int) ($proposed['invoice_id'] ?? 0);
        $paidOn = trim((string) ($proposed['paid_on'] ?? ''));
        $amount = (int) ($proposed['amount'] ?? 0);
        $method = trim((string) ($proposed['method'] ?? ''));
        $notes = isset($proposed['notes']) && is_string($proposed['notes']) ? $proposed['notes'] : null;

        if ($invoiceId < 1 || $paidOn === '' || $amount < 1 || $method === '') {
            throw new InvalidArgumentException('Data pembayaran pada kasus K8 tidak lengkap.');
        }

        try {
            $payment = $this->payments->record(
                $invoiceId,
                $paidOn,
                $amount,
                $method,
                $notes,
                $actor,
                true,
                true,
            );
        } catch (RuntimeException|InvalidArgumentException $exception) {
            throw new InvalidArgumentException($exception->getMessage(), 0, $exception);
        }

        if ($payment === null) {
            throw new InvalidArgumentException('Pembayaran pada kasus K8 tidak tersimpan.');
        }

        $case->entry_id = (int) $payment->id;
    }
}
