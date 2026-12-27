<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Policies\DataExportPolicy;
use App\Services\Audit\AuditLogger;
use App\Services\Export\DataExportService;
use App\Services\Export\ExportException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DataExportController extends Controller
{
    public function __construct(
        private readonly DataExportService $exports,
        private readonly AuditLogger $audit,
    ) {}

    public function index(): RedirectResponse
    {
        Gate::authorize('viewAny', DataExportPolicy::class);

        return redirect()->to('/pengaturan#ekspor');
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', DataExportPolicy::class);

        $actor = (string) $request->user()?->email;

        try {
            $result = $this->exports->run($actor, 'manual');
        } catch (ExportException $exception) {
            return back()->withErrors(['export' => $exception->getMessage()]);
        }

        $message = 'Arsip ekspor dibuat: '.$result->id;
        Inertia::flash('status', $message);

        return redirect()
            ->to('/pengaturan#ekspor')
            ->with('status', $message);
    }

    public function download(Request $request, string $export): StreamedResponse
    {
        Gate::authorize('download', DataExportPolicy::class);

        $path = $this->exports->findExportPath($export);

        if ($path === null) {
            abort(404, 'Arsip ekspor tidak ditemukan.');
        }

        $size = (int) filesize($path);

        $this->audit->log((string) $request->user()?->email, 'data_export_downloaded', [
            'id' => $export,
            'size' => $size,
        ]);

        return response()->stream(
            function () use ($path): void {
                $stream = fopen($path, 'rb');

                if ($stream === false) {
                    return;
                }

                try {
                    fpassthru($stream);
                } finally {
                    fclose($stream);
                }
            },
            200,
            [
                'Content-Type' => 'application/octet-stream',
                'Content-Disposition' => 'attachment; filename="'.$export.'"',
                'Content-Length' => (string) $size,
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }

    public function destroy(Request $request, string $export): RedirectResponse
    {
        Gate::authorize('delete', DataExportPolicy::class);

        try {
            $this->exports->delete($export, (string) $request->user()?->email);
        } catch (ExportException $exception) {
            abort(404, $exception->getMessage());
        }

        $message = 'Arsip ekspor dihapus: '.$export;
        Inertia::flash('status', $message);

        return redirect()
            ->to('/pengaturan#ekspor')
            ->with('status', $message);
    }
}
