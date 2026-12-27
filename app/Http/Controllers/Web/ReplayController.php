<?php

namespace App\Http\Controllers\Web;

use App\Enums\EntryType;
use App\Exceptions\Replay\ReplayUnavailableException;
use App\Exceptions\Replay\StaleReplayPreviewException;
use App\Http\Controllers\Controller;
use App\Models\IncomingMessage;
use App\Policies\ReplayPolicy;
use App\Services\Parser\Ai\AiUnavailableException;
use App\Services\Parser\Decision\Decision;
use App\Services\Replay\ReplayPreview;
use App\Services\Replay\ReplayService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

class ReplayController extends Controller
{
    private const SESSION_KEY = 'replay.preview';

    public function __construct(
        private readonly ReplayService $replay,
    ) {}

    public function store(Request $request, string $entryType, int $entryId): RedirectResponse
    {
        Gate::authorize('preview', ReplayPolicy::class);

        $type = EntryType::tryFrom($entryType);

        if (! in_array($type, [EntryType::Schedule, EntryType::Expense], true) || $entryId < 1) {
            return back()->withErrors(['replay' => 'Jenis entri ini tidak dapat diproses ulang.']);
        }

        try {
            $preview = $this->replay->preview($type, $entryId, (string) $request->user()->email);
        } catch (ReplayUnavailableException|StaleReplayPreviewException|AiUnavailableException|InvalidArgumentException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        if ($preview->conflictCaseId !== null) {
            $request->session()->forget(self::SESSION_KEY);

            return back()->with(
                'status',
                'Entri lama sudah diedit admin. Kasus K2 dibuka untuk ditinjau tanpa menimpa entri lama.',
            );
        }

        if (! $preview->typeChanged && $preview->diff->isEmpty()) {
            $this->replay->discard($preview);
            $request->session()->forget(self::SESSION_KEY);

            return back()->with('status', 'tidak ada perubahan.');
        }

        $payload = $preview->toArray();
        $request->session()->put(self::SESSION_KEY, $payload);

        return back()
            ->with('status', 'Pratinjau proses ulang siap dikonfirmasi.')
            ->with('replay_preview', $payload);
    }

    public function storeFailed(Request $request, int $messageId): RedirectResponse
    {
        Gate::authorize('preview', ReplayPolicy::class);

        if ($messageId < 1) {
            return back()->withErrors(['replay' => 'Pesan masuk tidak ditemukan.']);
        }

        try {
            $result = $this->replay->replayFailedMessage($messageId, (string) $request->user()->email);
        } catch (ReplayUnavailableException|StaleReplayPreviewException|AiUnavailableException|InvalidArgumentException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        if ($result === null) {
            $lastError = IncomingMessage::query()->whereKey($messageId)->value('last_error');

            return back()->with(
                'error',
                $lastError === 'ai_unavailable'
                    ? 'AI sedang tidak tersedia; tidak ada perubahan.'
                    : 'hasil proses ulang tidak valid; ubah manual',
            );
        }

        if ($result instanceof Decision) {
            $request->session()->forget(self::SESSION_KEY);

            return back()->with(
                'status',
                $result->needsQuestion()
                    ? 'Pesan masih ambigu; konfirmasi dikirim lewat bot.'
                    : 'tidak ada perubahan.',
            );
        }

        if (! $result->typeChanged && $result->diff->isEmpty()) {
            $this->replay->discard($result);
            $request->session()->forget(self::SESSION_KEY);

            return back()->with('status', 'tidak ada perubahan.');
        }

        $payload = $result->toArray();
        $request->session()->put(self::SESSION_KEY, $payload);

        return back()
            ->with('status', 'Pratinjau proses ulang siap dikonfirmasi.')
            ->with('replay_preview', $payload);
    }

    public function apply(Request $request): RedirectResponse
    {
        Gate::authorize('apply', ReplayPolicy::class);

        $preview = ReplayPreview::tryFromArray($request->session()->get(self::SESSION_KEY));

        if (! $preview instanceof ReplayPreview) {
            return back()->with('error', 'pratinjau proses ulang sudah tidak berlaku; ulangi pratinjau');
        }

        $validated = $request->validate([
            'parse_result_id' => ['nullable', 'integer'],
            'confirm_type_change' => ['nullable', 'boolean'],
            'cancel' => ['nullable', 'boolean'],
        ]);

        if (isset($validated['parse_result_id'])
            && (int) $validated['parse_result_id'] !== $preview->parseResultId) {
            return back()->with('error', 'pratinjau proses ulang sudah tidak berlaku; ulangi pratinjau');
        }

        if ($request->boolean('cancel')) {
            $this->replay->discard($preview);
            $request->session()->forget(self::SESSION_KEY);

            return back()->with('status', 'Proses ulang dibatalkan. Tidak ada perubahan.');
        }

        try {
            $result = $this->replay->apply(
                $preview,
                (string) $request->user()->email,
                $request->boolean('confirm_type_change'),
            );
        } catch (StaleReplayPreviewException|ReplayUnavailableException $exception) {
            $request->session()->forget(self::SESSION_KEY);

            return back()->with('error', $exception->getMessage());
        }

        $request->session()->forget(self::SESSION_KEY);

        return back()
            ->with('status', (string) ($result['message'] ?? 'Proses ulang diterapkan.'))
            ->with('replay_result', $result);
    }
}
