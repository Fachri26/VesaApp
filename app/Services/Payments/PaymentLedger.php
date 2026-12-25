<?php

namespace App\Services\Payments;

use App\Exceptions\Documents\DocumentLockedException;
use App\Exceptions\Documents\InvalidTransitionException;
use App\Exceptions\Documents\PaymentRejectedException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PDOException;

class PaymentLedger
{
    public function reverse(int $paymentId, string $actor, string $reason): int
    {
        return $this->run(function () use ($paymentId, $actor, $reason): int {
            $row = DB::selectOne(
                'SELECT public.fn_payment_reverse(?, ?, ?) AS reversal_id',
                [$paymentId, $actor, $reason],
            );

            return (int) $row->reversal_id;
        });
    }

    public function net(int $invoiceId): int
    {
        $row = DB::selectOne(
            'SELECT COALESCE(SUM(CASE WHEN reversal_of_id IS NULL THEN amount ELSE -amount END), 0) AS net
               FROM public.payments
              WHERE invoice_id = ?',
            [$invoiceId],
        );

        return (int) $row->net;
    }

    /**
     * Sisa tagihan = total invoice - pembayaran bersih (integer rupiah).
     */
    public function sisa(int $invoiceId): int
    {
        $row = DB::selectOne(
            'SELECT d.total - COALESCE((
                SELECT SUM(CASE WHEN p.reversal_of_id IS NULL THEN p.amount ELSE -p.amount END)
                  FROM public.payments p
                 WHERE p.invoice_id = d.id
            ), 0) AS sisa
               FROM public.documents d
              WHERE d.id = ?',
            [$invoiceId],
        );

        return $row === null ? 0 : (int) $row->sisa;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function run(callable $callback): mixed
    {
        try {
            return DB::transaction(static fn () => $callback());
        } catch (QueryException $exception) {
            $state = $this->sqlState($exception);
            $message = $exception->getMessage();

            if ($state === 'VD001' || str_contains($message, 'DOCUMENT_LOCKED')) {
                throw new DocumentLockedException($this->domainMessage($message, 'Dokumen terkunci.'));
            }

            if ($state === 'VD002' || str_contains($message, 'INVALID_TRANSITION')) {
                throw new InvalidTransitionException($this->domainMessage($message, 'Transisi status tidak sah.'));
            }

            if ($state === 'VD003' || str_contains($message, 'PAYMENT_REJECTED')) {
                throw new PaymentRejectedException($this->domainMessage($message, 'Pembayaran ditolak.'));
            }

            if ($state === 'VD004' || str_contains($message, 'VALIDATION_FAILED')) {
                throw new InvalidArgumentException($this->domainMessage($message, 'Data pembayaran tidak valid.'));
            }

            throw $exception;
        }
    }

    private function sqlState(QueryException $exception): string
    {
        $previous = $exception->getPrevious();

        if ($previous instanceof PDOException) {
            $info = $previous->errorInfo;
            if (is_array($info) && isset($info[0]) && is_string($info[0])) {
                return $info[0];
            }

            return (string) $previous->getCode();
        }

        return (string) $exception->getCode();
    }

    private function domainMessage(string $message, string $fallback): string
    {
        if (preg_match('/(?:DOCUMENT_LOCKED|INVALID_TRANSITION|PAYMENT_REJECTED|VALIDATION_FAILED):\s*(.+?)(?:\s*\(Connection:|\s*\(SQL:)/s', $message, $matches) === 1) {
            return trim($matches[1]);
        }

        if (preg_match('/(?:DOCUMENT_LOCKED|INVALID_TRANSITION|PAYMENT_REJECTED|VALIDATION_FAILED):\s*(.+)$/s', $message, $matches) === 1) {
            return trim($matches[1]);
        }

        return $fallback;
    }
}
