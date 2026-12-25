<?php

namespace App\Http\Controllers\Web;

use App\Enums\DocumentStatus;
use App\Exceptions\Documents\DocumentLockedException;
use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Models\DocumentSnapshot;
use App\Services\Documents\DocumentFinalizer;
use App\Services\Documents\FinalPdfStore;
use App\Services\Documents\Pdf\DocumentPdfRenderer;
use App\Services\Documents\Pdf\PdfPayloadBuilder;
use App\Services\Documents\SnapshotBuilder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DocumentFinalizeController extends Controller
{
    public function __construct(
        private readonly DocumentFinalizer $finalizer,
        private readonly SnapshotBuilder $snapshots,
        private readonly PdfPayloadBuilder $payloads,
        private readonly DocumentPdfRenderer $renderer,
        private readonly FinalPdfStore $pdfs,
    ) {}

    public function store(Request $request, Document $document): RedirectResponse
    {
        Gate::authorize('finalize', $document);

        try {
            $result = $this->finalizer->finalize(
                (int) $document->id,
                (string) $request->user()?->email,
            );
        } catch (InvalidArgumentException|DocumentLockedException $exception) {
            return back()->withErrors(['document' => $exception->getMessage()]);
        } catch (\Throwable $exception) {
            report($exception);

            return back()->withErrors(['document' => 'Dokumen gagal difinalkan. Silakan coba lagi.']);
        }

        if ($result->alreadyFinalized) {
            return $this->redirectWithStatus($document, 'Dokumen sudah difinalkan.');
        }

        return $this->redirectWithStatus($document, 'Dokumen berhasil difinalkan.');
    }

    private function redirectWithStatus(Document $document, string $message): RedirectResponse
    {
        Inertia::flash('status', $message);

        return redirect()
            ->route('documents.show', $document)
            ->with('status', $message);
    }

    public function pdf(Request $request, Document $document): StreamedResponse
    {
        Gate::authorize('download', $document);

        $fresh = $document->fresh();

        if (! $fresh instanceof Document) {
            abort(404);
        }

        $status = $fresh->status?->value ?? (string) $fresh->status;

        if ($status !== DocumentStatus::Draft->value) {
            $snapshot = DocumentSnapshot::query()
                ->where('document_id', $fresh->id)
                ->orderByDesc('version')
                ->first(['id', 'version', 'pdf_path']);

            $path = $snapshot?->pdf_path;
            $bytes = is_string($path) && $path !== '' ? $this->pdfs->get($path) : null;

            if ($bytes === null) {
                abort(404, 'PDF dokumen tidak ditemukan.');
            }

            return $this->streamPdf($bytes, $fresh);
        }

        try {
            $payload = $this->snapshots->build((int) $fresh->id);
            $view = $this->payloads->build($payload);
            $bytes = $this->renderer->render($view);
        } catch (\Throwable $exception) {
            report($exception);

            abort(422, 'Pratinjau PDF tidak dapat dibuat.');
        }

        return $this->streamPdf($bytes, $fresh);
    }

    public function pdfVersion(Request $request, Document $document, int $version): StreamedResponse
    {
        Gate::authorize('download', $document);

        $snapshot = DocumentSnapshot::query()
            ->where('document_id', $document->id)
            ->where('version', $version)
            ->first(['id', 'version', 'pdf_path']);

        $path = $snapshot?->pdf_path;
        $bytes = is_string($path) && $path !== '' ? $this->pdfs->get($path) : null;

        if ($bytes === null) {
            abort(404, 'PDF versi dokumen tidak ditemukan.');
        }

        return $this->streamPdf($bytes, $document, $version);
    }

    private function streamPdf(string $bytes, Document $document, ?int $version = null): StreamedResponse
    {
        $base = $document->number ?? 'draft-'.$document->id;

        if ($version !== null) {
            $base .= '-v'.$version;
        }

        $filename = preg_replace('/[^A-Za-z0-9._-]+/', '-', $base) ?: 'dokumen';

        return response()->stream(
            function () use ($bytes): void {
                echo $bytes;
            },
            200,
            [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="'.$filename.'.pdf"',
                'Content-Length' => (string) strlen($bytes),
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }
}
