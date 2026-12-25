<?php

namespace App\Services\Documents;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Models\Document;
use App\Models\DocumentSnapshot;
use App\Services\Documents\Pdf\DocumentPdfRenderer;
use App\Services\Documents\Pdf\PdfPayloadBuilder;
use App\Services\Payments\PaymentLedger;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use OverflowException;

class DocumentFinalizer
{
    public function __construct(
        private readonly DocumentStateMachine $state,
        private readonly SnapshotBuilder $snapshots,
        private readonly PdfPayloadBuilder $payloads,
        private readonly DocumentPdfRenderer $renderer,
        private readonly FinalPdfStore $pdfs,
        private readonly DocumentCalculator $calculator,
        private readonly PaymentLedger $ledger,
    ) {}

    public function finalize(int $documentId, string $actor): FinalizeResult
    {
        $storedPath = null;

        try {
            return DB::transaction(function () use ($documentId, $actor, &$storedPath): FinalizeResult {
                DB::statement("SET LOCAL TIME ZONE 'UTC'");

                $document = Document::query()
                    ->whereKey($documentId)
                    ->lockForUpdate()
                    ->first();

                if (! $document instanceof Document) {
                    throw new InvalidArgumentException('Dokumen tidak ditemukan.');
                }

                $status = $document->status?->value ?? (string) $document->status;

                if ($status !== DocumentStatus::Draft->value && $document->unlocked_at === null) {
                    return new FinalizeResult(
                        documentId: (int) $document->id,
                        number: (string) ($document->number ?? ''),
                        version: (int) $document->version,
                        status: $status,
                        pdfPath: $this->latestPdfPath((int) $document->id),
                        alreadyFinalized: true,
                    );
                }

                $type = $document->type?->value ?? (string) $document->type;
                $rawItems = $this->snapshots->rawItems($documentId);
                $total = $this->resolveTotal($document, $type, $rawItems);

                $isDraft = $status === DocumentStatus::Draft->value;

                if ($isDraft) {
                    $number = $this->state->allocateNumber($documentId, $actor);
                    $targetStatus = $this->targetStatus($document, $total);
                } else {
                    $number = (string) $document->number;
                    $targetStatus = $this->relockStatus($document, $total, $status);
                }

                $payload = $this->snapshots->build($documentId, $number, $targetStatus);
                $view = $this->payloads->build($payload);
                $bytes = $this->renderer->render($view);

                $newVersion = (int) $document->version + 1;
                $storedPath = $this->pdfs->store($documentId, $newVersion, $bytes);

                $this->state->finalize($documentId, $number, $payload, $storedPath, $actor);

                return new FinalizeResult(
                    documentId: $documentId,
                    number: $number,
                    version: $newVersion,
                    status: $targetStatus,
                    pdfPath: $storedPath,
                    alreadyFinalized: false,
                );
            }, 1);
        } catch (\Throwable $exception) {
            if ($storedPath !== null) {
                try {
                    $this->pdfs->delete($storedPath);
                } catch (\Throwable) {
                    // Berkas sementara yang gagal dihapus tidak boleh menutupi galat utama.
                }
            }

            throw $exception;
        }
    }

    /**
     * @param  list<array{type: string, description: string, qty: string, unit: string|null, unit_price: int, position: int}>  $rawItems
     */
    private function resolveTotal(Document $document, string $type, array $rawItems): int
    {
        if ($type === DocumentType::Receipt->value) {
            $hasDetail = DB::table('receipt_details')->where('document_id', $document->id)->exists();
            $hasPivot = DB::table('receipt_payments')->where('receipt_id', $document->id)->exists();

            if ($hasDetail && ! $hasPivot) {
                // Kwitansi langsung wajib melalui ReceiptService::finalizeDirect yang mencatat pembayaran lebih dulu.
                throw new InvalidArgumentException('Kwitansi langsung harus difinalkan melalui jalur kwitansi langsung.');
            }
        }

        if ($type === DocumentType::Receipt->value && $rawItems === []) {
            $linked = DB::table('receipt_payments')
                ->join('payments', 'payments.id', '=', 'receipt_payments.payment_id')
                ->where('receipt_payments.receipt_id', $document->id)
                ->pluck('payments.amount');

            if ($linked->isNotEmpty()) {
                $sum = 0;

                foreach ($linked as $amount) {
                    $sum += (int) $amount;
                }

                if ($sum < 1 || $sum > Money::MAX_SAFE) {
                    throw new InvalidArgumentException('Total kwitansi tidak valid.');
                }

                if ($sum !== (int) $document->total) {
                    throw new InvalidArgumentException('Total kwitansi tidak sesuai jumlah pembayaran yang dirujuk.');
                }

                return $sum;
            }

            $detail = DB::table('receipt_details')->where('document_id', $document->id)->first();

            if (
                $detail === null
                || trim((string) $detail->payer_name) === ''
                || trim((string) $detail->category) === ''
                || trim((string) $detail->method) === ''
            ) {
                throw new InvalidArgumentException('Data kwitansi langsung belum lengkap.');
            }

            // Kwitansi langsung wajib melalui ReceiptService::finalizeDirect yang mencatat pembayaran lebih dulu.
            throw new InvalidArgumentException('Kwitansi langsung harus difinalkan melalui jalur kwitansi langsung.');
        }

        if ($rawItems === []) {
            throw new InvalidArgumentException('Dokumen harus memiliki minimal satu item sebelum difinalkan.');
        }

        $taxPercent = $this->normalizeDecimal($document->getRawOriginal('tax_percent'));

        try {
            $totals = $this->calculator->calculate(
                array_map(static fn (array $item): array => [
                    'qty' => $item['qty'],
                    'unit_price' => $item['unit_price'],
                ], $rawItems),
                (int) $document->discount,
                $taxPercent,
            );
        } catch (InvalidArgumentException|OverflowException) {
            throw new InvalidArgumentException('Total dokumen tidak dapat dihitung ulang. Periksa item dan diskon.');
        }

        if ($totals->total !== (int) $document->total) {
            throw new InvalidArgumentException('Total dokumen tidak sesuai hasil perhitungan ulang. Perbarui draft lalu coba lagi.');
        }

        return $totals->total;
    }

    private function targetStatus(Document $document, int $total): string
    {
        $type = $document->type?->value ?? (string) $document->type;

        if ($type === DocumentType::Quote->value) {
            return DocumentStatus::Terkirim->value;
        }

        if ($type === DocumentType::Receipt->value) {
            return DocumentStatus::Terbit->value;
        }

        $net = $this->ledger->net((int) $document->id);

        if ($net <= 0) {
            return DocumentStatus::Terkirim->value;
        }

        if ($net < $total) {
            return DocumentStatus::DibayarSebagian->value;
        }

        return DocumentStatus::Lunas->value;
    }

    private function relockStatus(Document $document, int $total, string $current): string
    {
        $type = $document->type?->value ?? (string) $document->type;

        if ($type !== DocumentType::Invoice->value || $current === DocumentStatus::Dibatalkan->value) {
            return $current;
        }

        return $this->targetStatus($document, $total);
    }

    private function latestPdfPath(int $documentId): ?string
    {
        $path = DocumentSnapshot::query()
            ->where('document_id', $documentId)
            ->orderByDesc('version')
            ->value('pdf_path');

        return is_string($path) && $path !== '' ? $path : null;
    }

    private function normalizeDecimal(mixed $value): string
    {
        $text = trim((string) $value);

        if ($text === '') {
            return '0';
        }

        if (str_contains($text, '.')) {
            $text = rtrim(rtrim($text, '0'), '.');
        }

        $text = ltrim($text, '0');

        if ($text === '' || $text[0] === '.') {
            $text = '0'.$text;
        }

        return $text;
    }
}
