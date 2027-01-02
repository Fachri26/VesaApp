<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\AccessToken;
use App\Models\Document;
use App\Models\DocumentSnapshot;
use App\Policies\PortalPolicy;
use App\Services\Documents\FinalPdfStore;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PortalDocumentController extends Controller
{
    public function __construct(
        private readonly PortalPolicy $policy,
        private readonly FinalPdfStore $pdfs,
    ) {}

    public function file(Request $request): StreamedResponse|Response
    {
        $pathDocumentId = (int) $request->route('document');
        $queryDocumentId = (int) $request->query('document_id');
        $tokenId = (int) $request->query('access_token_id');

        if (
            $pathDocumentId <= 0
            || $pathDocumentId !== $queryDocumentId
            || $tokenId <= 0
        ) {
            return $this->notFound();
        }

        $token = AccessToken::query()->find($tokenId);

        if (! $token instanceof AccessToken || ! $token->isActive()) {
            return $this->notFound();
        }

        $document = Document::query()->find($pathDocumentId);

        if (! $document instanceof Document) {
            return $this->notFound();
        }

        if (! $this->policy->viewDocument($token, $document)->allowed()) {
            return $this->notFound();
        }

        $snapshot = DocumentSnapshot::query()
            ->where('document_id', $document->id)
            ->orderByDesc('version')
            ->first(['id', 'version', 'pdf_path']);

        $path = $snapshot?->pdf_path;
        $bytes = is_string($path) && $path !== '' ? $this->pdfs->get($path) : null;

        if ($bytes === null) {
            return $this->notFound();
        }

        $base = $document->number ?? 'dokumen-'.$document->id;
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

    private function notFound(): Response
    {
        return response('Dokumen tidak ditemukan.', 404, [
            'Content-Type' => 'text/plain; charset=UTF-8',
        ]);
    }
}
