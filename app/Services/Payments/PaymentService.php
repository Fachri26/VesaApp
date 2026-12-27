<?php

namespace App\Services\Payments;

use App\Enums\ConflictKind;
use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\EntryType;
use App\Exceptions\Documents\DocumentLockedException;
use App\Exceptions\Documents\InvalidTransitionException;
use App\Exceptions\Documents\PaymentRejectedException;
use App\Exceptions\Payments\OverpaymentException;
use App\Exceptions\Payments\SimilarPaymentException;
use App\Models\Payment;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Conflicts\ConflictCaseService;
use App\Services\Documents\DocumentDates;
use App\Services\Documents\Money;
use App\Services\Settings\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PDOException;

class PaymentService
{
    private const ALLOWED_INVOICE_STATUSES = [
        DocumentStatus::Draft->value,
        DocumentStatus::Terkirim->value,
        DocumentStatus::MenungguCair->value,
        DocumentStatus::DibayarSebagian->value,
    ];

    private const DIRECT_CATEGORIES = ['penjualan_langsung', 'servis_langsung'];

    public function __construct(
        private readonly PaymentLedger $ledger,
        private readonly ConflictCaseService $conflicts,
        private readonly AuditLogger $audit,
        private readonly DocumentDates $dates,
    ) {}

    public function record(
        int $invoiceId,
        string $paidOn,
        int $amount,
        string $method,
        ?string $notes,
        User|string $actor,
        bool $asOverpayment = false,
        bool $confirmSimilar = false,
    ): ?Payment {
        $actorName = $this->actorName($actor);
        $date = $this->normalizeDate($paidOn);
        $cleanMethod = $this->normalizeMethod($method);
        $cleanNotes = $this->normalizeNotes($notes);
        $this->assertAmount($amount);

        try {
            return DB::transaction(function () use (
                $invoiceId,
                $date,
                $amount,
                $cleanMethod,
                $cleanNotes,
                $actorName,
                $asOverpayment,
                $confirmSimilar,
            ): ?Payment {
                DB::statement("SET LOCAL TIME ZONE 'UTC'");

                $invoice = DB::table('documents')->where('id', $invoiceId)->lockForUpdate()->first();

                if ($invoice === null) {
                    throw new InvalidArgumentException('Invoice tidak ditemukan.');
                }

                if ((string) $invoice->type !== DocumentType::Invoice->value) {
                    throw new PaymentRejectedException('Pembayaran hanya dapat dicatat pada invoice.');
                }

                $status = (string) $invoice->status;

                if (! in_array($status, self::ALLOWED_INVOICE_STATUSES, true)) {
                    throw new PaymentRejectedException("Invoice berstatus {$status} tidak menerima pembayaran.");
                }

                $total = (int) $invoice->total;
                $net = $this->netFor($invoiceId);
                $sisa = $total - $net;
                $overpayment = $amount > $sisa;

                if ($asOverpayment && ! $overpayment) {
                    throw new InvalidArgumentException('Penanda kelebihan bayar hanya untuk nominal yang melebihi sisa tagihan.');
                }

                if ($overpayment && ! $asOverpayment) {
                    $option = (string) Settings::get('conflict.K8');

                    if ($option === 'A') {
                        throw new OverpaymentException($sisa, $amount - $sisa);
                    }

                    if ($option === 'C') {
                        $this->conflicts->open(
                            ConflictKind::K8,
                            EntryType::Payment,
                            null,
                            [
                                'invoice_id' => $invoiceId,
                                'paid_on' => $date,
                                'amount' => $amount,
                                'method' => $cleanMethod,
                                'notes' => $cleanNotes,
                            ],
                            null,
                            $actorName,
                        );

                        return null;
                    }

                    $asOverpayment = true;
                }

                $isOverpayment = $asOverpayment && $overpayment;
                $storedNotes = $cleanNotes;

                if ($isOverpayment && ($storedNotes === null || $storedNotes === '')) {
                    $storedNotes = 'kelebihan bayar';
                }

                $candidates = $this->similarCandidates($invoiceId, $date, $amount, $cleanMethod);
                $k9Option = (string) Settings::get('conflict.K9');
                $similarConfirmed = false;

                if ($candidates !== []) {
                    if ($k9Option === 'C') {
                        throw new SimilarPaymentException($candidates, $this->similarMessage($candidates, true));
                    }

                    if ($k9Option === 'A' && ! $confirmSimilar) {
                        throw new SimilarPaymentException($candidates, $this->similarMessage($candidates, false));
                    }

                    if ($k9Option === 'A' && $confirmSimilar) {
                        $similarConfirmed = true;
                    }
                }

                $payment = $this->insertPayment([
                    'invoice_id' => $invoiceId,
                    'paid_on' => $date,
                    'amount' => $amount,
                    'method' => $cleanMethod,
                    'category' => null,
                    'notes' => $storedNotes,
                    'is_overpayment' => $isOverpayment,
                ]);

                if ($similarConfirmed) {
                    $this->audit->log(
                        $actorName,
                        'payment_similar_confirmed',
                        [
                            'payment_id' => (int) $payment->id,
                            'invoice_id' => $invoiceId,
                            'amount' => $amount,
                            'method' => $cleanMethod,
                            'paid_on' => $date,
                            'confirmed_similar' => true,
                            'candidates' => $candidates,
                        ],
                        'payment',
                        (int) $payment->id,
                    );
                }

                if ($candidates !== [] && $k9Option === 'B') {
                    $this->conflicts->open(
                        ConflictKind::K9,
                        EntryType::Payment,
                        (int) $payment->id,
                        [
                            'payment_id' => (int) $payment->id,
                            'invoice_id' => $invoiceId,
                            'paid_on' => $date,
                            'amount' => $amount,
                            'method' => $cleanMethod,
                            'notes' => $storedNotes,
                            'candidates' => $candidates,
                        ],
                        null,
                        $actorName,
                    );
                }

                return $payment;
            });
        } catch (QueryException $exception) {
            throw $this->mapQueryException($exception);
        }
    }

    public function recordDirectSale(
        string $paidOn,
        int $amount,
        string $method,
        string $category,
        ?string $notes,
        User|string $actor,
        bool $confirmSimilar = false,
    ): Payment {
        $actorName = $this->actorName($actor);
        $date = $this->normalizeDate($paidOn);
        $cleanMethod = $this->normalizeMethod($method);
        $cleanNotes = $this->normalizeNotes($notes);
        $this->assertAmount($amount);

        if (! in_array($category, self::DIRECT_CATEGORIES, true)) {
            throw new InvalidArgumentException('Kategori pembayaran langsung tidak dikenal.');
        }

        try {
            return DB::transaction(function () use (
                $date,
                $amount,
                $cleanMethod,
                $category,
                $cleanNotes,
                $actorName,
                $confirmSimilar,
            ): Payment {
                DB::statement("SET LOCAL TIME ZONE 'UTC'");

                $candidates = $this->similarCandidates(null, $date, $amount, $cleanMethod);
                $k9Option = (string) Settings::get('conflict.K9');
                $similarConfirmed = false;

                if ($candidates !== []) {
                    if ($k9Option === 'C') {
                        throw new SimilarPaymentException($candidates, $this->similarMessage($candidates, true));
                    }

                    if ($k9Option === 'A' && ! $confirmSimilar) {
                        throw new SimilarPaymentException($candidates, $this->similarMessage($candidates, false));
                    }

                    if ($k9Option === 'A' && $confirmSimilar) {
                        $similarConfirmed = true;
                    }
                }

                $payment = $this->insertPayment([
                    'invoice_id' => null,
                    'paid_on' => $date,
                    'amount' => $amount,
                    'method' => $cleanMethod,
                    'category' => $category,
                    'notes' => $cleanNotes,
                    'is_overpayment' => false,
                ]);

                $this->audit->log(
                    $actorName,
                    'payment_recorded',
                    [
                        'payment_id' => (int) $payment->id,
                        'invoice_id' => null,
                        'category' => $category,
                        'amount' => $amount,
                        'method' => $cleanMethod,
                        'paid_on' => $date,
                        'is_overpayment' => false,
                        'reversal_of_id' => null,
                    ],
                    'payment',
                    (int) $payment->id,
                );

                if ($similarConfirmed) {
                    $this->audit->log(
                        $actorName,
                        'payment_similar_confirmed',
                        [
                            'payment_id' => (int) $payment->id,
                            'invoice_id' => null,
                            'category' => $category,
                            'amount' => $amount,
                            'method' => $cleanMethod,
                            'paid_on' => $date,
                            'confirmed_similar' => true,
                            'candidates' => $candidates,
                        ],
                        'payment',
                        (int) $payment->id,
                    );
                }

                if ($candidates !== [] && $k9Option === 'B') {
                    $this->conflicts->open(
                        ConflictKind::K9,
                        EntryType::Payment,
                        (int) $payment->id,
                        [
                            'payment_id' => (int) $payment->id,
                            'invoice_id' => null,
                            'category' => $category,
                            'paid_on' => $date,
                            'amount' => $amount,
                            'method' => $cleanMethod,
                            'notes' => $cleanNotes,
                            'candidates' => $candidates,
                        ],
                        null,
                        $actorName,
                    );
                }

                return $payment;
            });
        } catch (QueryException $exception) {
            throw $this->mapQueryException($exception);
        }
    }

    public function reverse(int $paymentId, string $reason, User|string $actor): Payment
    {
        $actorName = $this->actorName($actor);
        $cleanReason = trim($reason);

        if (mb_strlen($cleanReason) < 10) {
            throw new InvalidArgumentException('Alasan pembalikan minimal 10 karakter.');
        }

        try {
            $reversalId = $this->ledger->run(function () use ($paymentId, $cleanReason, $actorName): int {
                DB::statement("SET LOCAL TIME ZONE 'UTC'");

                // Pembayaran tidak memiliki hak UPDATE; gunakan advisory lock
                // yang sama dengan pembuatan kwitansi dari pembayaran.
                DB::selectOne(
                    'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))',
                    ['payment:'.$paymentId],
                );

                $payment = DB::table('payments')->where('id', $paymentId)->first();

                if ($payment === null) {
                    throw new PaymentRejectedException('Pembayaran tidak ditemukan.');
                }

                if ($payment->reversal_of_id !== null) {
                    throw new PaymentRejectedException('Pembalik tidak dapat dibalik.');
                }

                if (DB::table('payments')->where('reversal_of_id', $paymentId)->exists()) {
                    throw new PaymentRejectedException('Pembayaran sudah dibalik.');
                }

                if ($payment->invoice_id !== null) {
                    $status = DB::table('documents')->where('id', (int) $payment->invoice_id)->value('status');

                    if ((string) $status === DocumentStatus::Dibatalkan->value) {
                        throw new PaymentRejectedException('Invoice dibatalkan tidak menerima pembalik.');
                    }
                }

                $row = DB::selectOne(
                    'SELECT public.fn_payment_reverse(?, ?, ?) AS reversal_id',
                    [$paymentId, $actorName, $cleanReason],
                );

                return (int) $row->reversal_id;
            });
        } catch (QueryException $exception) {
            throw $this->mapQueryException($exception);
        }

        $reversal = Payment::query()->find($reversalId);

        if (! $reversal instanceof Payment) {
            throw new PaymentRejectedException('Pembalik pembayaran gagal dibuat.');
        }

        return $reversal;
    }

    public function creditBalance(int $invoiceId): int
    {
        $total = (int) (DB::table('documents')->where('id', $invoiceId)->value('total') ?? 0);
        $net = $this->ledger->net($invoiceId);

        return max(0, $net - $total);
    }

    /**
     * Kandidat pembayaran mirip: baris lain pada invoice yang sama (atau
     * sama-sama penjualan langsung), bukan pembalik, belum dibalik, nominal,
     * tanggal, dan metode sama, dicatat dalam 24 jam terakhir (UTC).
     *
     * @return list<array{id: int, invoice_id: int|null, paid_on: string, amount: int, method: string, category: string|null, created_at: string|null}>
     */
    public function similarCandidates(
        ?int $invoiceId,
        string $paidOn,
        int $amount,
        string $method,
    ): array {
        $since = now('UTC')->subHours(24);

        $query = DB::table('payments as p')
            ->whereNull('p.reversal_of_id')
            ->whereNotExists(function ($sub): void {
                $sub->select(DB::raw('1'))
                    ->from('payments as r')
                    ->whereColumn('r.reversal_of_id', 'p.id');
            })
            ->where('p.amount', $amount)
            ->whereDate('p.paid_on', $paidOn)
            ->where('p.method', $method)
            ->where('p.created_at', '>=', $since);

        if ($invoiceId !== null) {
            $query->where('p.invoice_id', $invoiceId);
        } else {
            $query->whereNull('p.invoice_id');
        }

        return $query
            ->orderByDesc('p.created_at')
            ->orderByDesc('p.id')
            ->get(['p.id', 'p.invoice_id', 'p.paid_on', 'p.amount', 'p.method', 'p.category', 'p.created_at'])
            ->map(static fn ($row): array => [
                'id' => (int) $row->id,
                'invoice_id' => $row->invoice_id !== null ? (int) $row->invoice_id : null,
                'paid_on' => CarbonImmutable::parse((string) $row->paid_on, DocumentDates::TIMEZONE)->toDateString(),
                'amount' => (int) $row->amount,
                'method' => (string) $row->method,
                'category' => $row->category !== null ? (string) $row->category : null,
                'created_at' => $row->created_at !== null
                    ? CarbonImmutable::parse((string) $row->created_at)->utc()->format('Y-m-d\TH:i:s\Z')
                    : null,
            ])
            ->all();
    }

    public function receiptWarning(Payment $payment): ?string
    {
        $numbers = DB::table('receipt_payments')
            ->join('documents', 'documents.id', '=', 'receipt_payments.receipt_id')
            ->where('receipt_payments.payment_id', (int) $payment->id)
            ->where('documents.type', DocumentType::Receipt->value)
            ->where('documents.status', DocumentStatus::Terbit->value)
            ->orderBy('documents.id')
            ->pluck('documents.number')
            ->filter(static fn ($number): bool => is_string($number) && $number !== '')
            ->values()
            ->all();

        if ($numbers === []) {
            return null;
        }

        return 'Kwitansi '.implode(', ', $numbers).' tetap berlaku sebagai dokumen historis dan tidak berubah.';
    }

    private function netFor(int $invoiceId): int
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
     * @param  array<string, mixed>  $attributes
     */
    private function insertPayment(array $attributes): Payment
    {
        $now = now('UTC');

        $id = DB::table('payments')->insertGetId([
            'invoice_id' => $attributes['invoice_id'],
            'reversal_of_id' => null,
            'paid_on' => $attributes['paid_on'],
            'amount' => DB::raw((string) (int) $attributes['amount']),
            'method' => $attributes['method'],
            'category' => $attributes['category'],
            'notes' => $attributes['notes'],
            'is_overpayment' => $attributes['is_overpayment'],
            'created_at' => $now,
            'updated_at' => $now,
        ], 'id');

        $payment = Payment::query()->find($id);

        if (! $payment instanceof Payment) {
            throw new PaymentRejectedException('Pembayaran gagal disimpan.');
        }

        return $payment;
    }

    private function normalizeDate(string $paidOn): string
    {
        $value = trim($paidOn);

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            throw new InvalidArgumentException('Tanggal pembayaran tidak valid.');
        }

        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, DocumentDates::TIMEZONE);
        } catch (\Throwable) {
            throw new InvalidArgumentException('Tanggal pembayaran tidak valid.');
        }

        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException('Tanggal pembayaran tidak valid.');
        }

        $today = CarbonImmutable::now(DocumentDates::TIMEZONE)->startOfDay();

        if ($date->greaterThan($today)) {
            throw new InvalidArgumentException('Tanggal pembayaran tidak boleh setelah hari ini (WIB).');
        }

        return $value;
    }

    private function normalizeMethod(string $method): string
    {
        $value = trim($method);

        if ($value === '') {
            throw new InvalidArgumentException('Metode pembayaran wajib diisi.');
        }

        if (mb_strlen($value) > 50) {
            throw new InvalidArgumentException('Metode pembayaran maksimal 50 karakter.');
        }

        return $value;
    }

    private function normalizeNotes(?string $notes): ?string
    {
        if ($notes === null) {
            return null;
        }

        $value = trim($notes);

        if ($value === '') {
            return null;
        }

        if (mb_strlen($value) > 500) {
            throw new InvalidArgumentException('Catatan pembayaran maksimal 500 karakter.');
        }

        return $value;
    }

    private function assertAmount(int $amount): void
    {
        if ($amount < 1) {
            throw new InvalidArgumentException('Nominal pembayaran harus lebih dari 0.');
        }

        if ($amount > Money::MAX_SAFE) {
            throw new InvalidArgumentException('Nominal pembayaran melebihi batas aman.');
        }
    }

    /**
     * @param  list<array<string, mixed>>  $candidates
     */
    private function similarMessage(array $candidates, bool $permanent): string
    {
        $first = $candidates[0] ?? null;
        $summary = '';

        if (is_array($first)) {
            $paidOn = CarbonImmutable::parse((string) $first['paid_on'], DocumentDates::TIMEZONE);
            $createdAt = $first['created_at'] !== null
                ? CarbonImmutable::parse((string) $first['created_at'])
                : null;
            $summary = sprintf(
                '%s, Rp %s, metode %s, dicatat %s',
                $this->dates->formatTanggal($paidOn),
                number_format((int) $first['amount'], 0, ',', '.'),
                (string) $first['method'],
                $createdAt !== null
                    ? $this->dates->formatTanggal($createdAt).' '.$this->dates->formatJam($createdAt)
                    : '-',
            );
        }

        if ($permanent) {
            return "Pembayaran mirip ditolak: {$summary}.";
        }

        return "Pembayaran mirip sudah tercatat: {$summary}. Konfirmasi untuk tetap menyimpan.";
    }

    private function actorName(User|string $actor): string
    {
        if ($actor instanceof User) {
            $email = trim((string) $actor->email);
        } else {
            $email = trim($actor);
        }

        if ($email === '') {
            throw new InvalidArgumentException('Aktor wajib diisi.');
        }

        return $email;
    }

    private function mapQueryException(QueryException $exception): \Throwable
    {
        $state = $this->sqlState($exception);
        $message = $exception->getMessage();

        if ($state === 'VD001' || str_contains($message, 'DOCUMENT_LOCKED')) {
            return new DocumentLockedException($this->domainMessage($message, 'Dokumen terkunci.'));
        }

        if ($state === 'VD002' || str_contains($message, 'INVALID_TRANSITION')) {
            return new InvalidTransitionException($this->domainMessage($message, 'Transisi status tidak sah.'));
        }

        if ($state === 'VD003' || str_contains($message, 'PAYMENT_REJECTED')) {
            return new PaymentRejectedException($this->domainMessage($message, 'Pembayaran ditolak.'));
        }

        if ($state === 'VD004' || str_contains($message, 'VALIDATION_FAILED')) {
            return new InvalidArgumentException($this->domainMessage($message, 'Data pembayaran tidak valid.'));
        }

        return $exception;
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
