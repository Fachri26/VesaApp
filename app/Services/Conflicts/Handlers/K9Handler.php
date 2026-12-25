<?php

namespace App\Services\Conflicts\Handlers;

use App\Enums\ConflictKind;
use App\Models\ConflictCase;
use App\Services\Conflicts\ConflictHandler;
use App\Services\Payments\PaymentService;
use InvalidArgumentException;
use RuntimeException;

class K9Handler implements ConflictHandler
{
    public function __construct(
        private readonly PaymentService $payments,
    ) {}

    public function kind(): string
    {
        return ConflictKind::K9->value;
    }

    /**
     * @return array<string, string>
     */
    public function options(): array
    {
        return [
            'A' => 'Pertahankan pembayaran yang sudah tercatat',
            'B' => 'Balikkan pembayaran mirip',
        ];
    }

    public function defaultOption(): string
    {
        return 'A';
    }

    public function apply(ConflictCase $case, string $option, string $actor): void
    {
        if ($option !== 'B') {
            return;
        }

        $proposed = is_array($case->proposed) ? $case->proposed : [];
        $paymentId = (int) ($proposed['payment_id'] ?? 0);

        if ($paymentId < 1) {
            throw new InvalidArgumentException('Data pembayaran pada kasus K9 tidak lengkap.');
        }

        try {
            $this->payments->reverse($paymentId, 'Pembayaran mirip dibalik setelah peninjauan', $actor);
        } catch (RuntimeException|InvalidArgumentException $exception) {
            throw new InvalidArgumentException($exception->getMessage(), 0, $exception);
        }
    }
}
