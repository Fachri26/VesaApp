<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\AccessToken;
use App\Models\Document;
use App\Policies\PortalPolicy;
use App\Services\Portal\PortalDataBuilder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\URL;
use Inertia\Inertia;
use Inertia\Response;

class PortalController extends Controller
{
    public function __construct(
        private readonly PortalDataBuilder $builder,
        private readonly PortalPolicy $policy,
    ) {}

    public function show(Request $request): Response
    {
        $token = $request->attributes->get('portal_token');

        if (! $token instanceof AccessToken) {
            abort(404);
        }

        $data = $this->builder->forToken($token);
        $plain = (string) $request->route('token');

        $data['documents'] = array_map(function (array $document) use ($plain): array {
            $document['download_url'] = route('portal.document.redirect', [
                'token' => $plain,
                'document' => $document['id'],
            ]);

            return $document;
        }, $data['documents']);

        return Inertia::render('Portal/Show', [
            'portal' => $data,
        ]);
    }

    public function documentRedirect(Request $request): RedirectResponse|HttpResponse
    {
        $token = $request->attributes->get('portal_token');
        $documentId = (int) $request->route('document');
        $document = $documentId > 0 ? Document::query()->find($documentId) : null;

        if (! $token instanceof AccessToken || ! $document instanceof Document) {
            return response('Dokumen tidak ditemukan.', 404, [
                'Content-Type' => 'text/plain; charset=UTF-8',
            ]);
        }

        if (! $this->policy->viewDocument($token, $document)->allowed()) {
            return response('Dokumen tidak ditemukan.', 404, [
                'Content-Type' => 'text/plain; charset=UTF-8',
            ]);
        }

        $url = URL::temporarySignedRoute('portal.document.file', now()->addMinutes(5), [
            'document' => (int) $document->id,
            'access_token_id' => (int) $token->id,
            'document_id' => (int) $document->id,
        ]);

        return redirect()->away($url, 302);
    }
}
