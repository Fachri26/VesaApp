<?php

namespace App\Http\Controllers\Web;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Exceptions\Documents\DocumentLockedException;
use App\Exceptions\Documents\InvalidTransitionException;
use App\Http\Controllers\Controller;
use App\Http\Requests\UnlockDocumentRequest;
use App\Models\Document;
use App\Services\Documents\DocumentUnlockService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use InvalidArgumentException;

class DocumentUnlockController extends Controller
{
    public function __construct(
        private readonly DocumentUnlockService $unlocks,
    ) {}

    public function unlock(UnlockDocumentRequest $request, Document $document): RedirectResponse
    {
        Gate::authorize('unlock', $document);

        try {
            $this->unlocks->unlock($document, (string) $request->validated('reason'), $request->user());
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors())->withInput();
        } catch (DocumentLockedException|InvalidTransitionException $exception) {
            return back()->withErrors(['document' => $exception->getMessage()]);
        }

        $message = 'Kunci dokumen dibuka.';
        Inertia::flash('status', $message);

        return redirect()->route('documents.show', $document)->with('status', $message);
    }

    public function replace(UnlockDocumentRequest $request, Document $document): RedirectResponse
    {
        Gate::authorize('replace', $document);

        try {
            $created = $this->unlocks->replaceWithNewDocument(
                $document,
                $request->user(),
                (string) $request->validated('reason'),
            );
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors())->withInput();
        } catch (DocumentLockedException|InvalidTransitionException|InvalidArgumentException $exception) {
            return back()->withErrors(['document' => $exception->getMessage()]);
        }

        $type = $created->type?->value ?? (string) $created->type;
        $oldOutcome = $type === DocumentType::Quote->value
            ? DocumentStatus::Ditolak->value
            : DocumentStatus::Dibatalkan->value;

        $message = "Dokumen baru dibuat sebagai Draft. Dokumen lama ditandai {$oldOutcome}.";
        Inertia::flash('status', $message);

        return redirect()->route('documents.edit', $created)->with('status', $message);
    }
}
