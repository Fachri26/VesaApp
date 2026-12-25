<?php

namespace App\Services\Documents;

use App\Exceptions\Documents\DocumentLockedException;
use App\Exceptions\Documents\InvalidTransitionException;
use App\Exceptions\Documents\PaymentRejectedException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PDOException;

class DocumentStateMachine
{
    public function allocateNumber(int $documentId, string $actor): string
    {
        return $this->run(function () use ($documentId, $actor): string {
            $row = DB::selectOne(
                'SELECT public.fn_document_allocate_number(?, ?) AS number',
                [$documentId, $actor],
            );

            return (string) $row->number;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function finalize(int $documentId, string $number, array $data, ?string $pdfPath, string $actor): void
    {
        $payload = json_encode($data, JSON_THROW_ON_ERROR);

        $this->run(function () use ($documentId, $number, $payload, $pdfPath, $actor): void {
            DB::select(
                'SELECT public.fn_document_finalize(?, ?, CAST(? AS jsonb), ?, ?)',
                [$documentId, $number, $payload, $pdfPath, $actor],
            );
        });
    }

    public function transition(int $documentId, string $to, string $actor, string $reason): void
    {
        $this->run(function () use ($documentId, $to, $actor, $reason): void {
            DB::select(
                'SELECT public.fn_document_transition(?, ?, ?, ?)',
                [$documentId, $to, $actor, $reason],
            );
        });
    }

    public function unlock(int $documentId, string $actor, string $reason): void
    {
        $this->run(function () use ($documentId, $actor, $reason): void {
            DB::select(
                'SELECT public.fn_document_unlock(?, ?, ?)',
                [$documentId, $actor, $reason],
            );
        });
    }

    public function beginEdit(int $documentId, string $actor, string $reason): void
    {
        $this->run(function () use ($documentId, $actor, $reason): void {
            DB::select(
                'SELECT public.fn_document_begin_edit(?, ?, ?)',
                [$documentId, $actor, $reason],
            );
        });
    }

    public function pruneEditGrants(): int
    {
        return $this->run(function (): int {
            $row = DB::selectOne('SELECT public.fn_document_prune_edit_grants() AS pruned');

            return (int) $row->pruned;
        });
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function run(callable $callback): mixed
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
                throw new InvalidArgumentException($this->domainMessage($message, 'Data dokumen tidak valid.'));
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
