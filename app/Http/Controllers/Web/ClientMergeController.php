<?php

namespace App\Http\Controllers\Web;

use App\Exceptions\Clients\InvalidMergeException;
use App\Http\Controllers\Controller;
use App\Http\Requests\MergeClientRequest;
use App\Models\Client;
use App\Policies\ClientMergePolicy;
use App\Services\Clients\ClientMergeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ClientMergeController extends Controller
{
    public function __construct(
        private readonly ClientMergeService $merges,
        private readonly ClientMergePolicy $policy,
    ) {}

    public function preview(Request $request, Client $client): Response
    {
        $this->policy->preview($request->user(), $client)->authorize();

        $candidates = Client::query()
            ->withCount('contacts')
            ->whereNull('archived_at')
            ->whereNull('merged_into_id')
            ->where('id', '<>', $client->id)
            ->orderBy('name')
            ->get()
            ->map(static fn (Client $candidate): array => [
                'id' => (int) $candidate->id,
                'name' => (string) $candidate->name,
                'type' => $candidate->type?->value ?? (string) $candidate->type,
                'address' => $candidate->address,
                'contact_count' => (int) $candidate->contacts_count,
            ])
            ->all();

        $duplicate = null;
        $preview = null;
        $mergeError = null;
        $duplicateParam = $request->query('duplikat');

        if (is_numeric($duplicateParam)) {
            $selected = Client::query()->withCount('contacts')->find((int) $duplicateParam);

            if ($selected instanceof Client) {
                $duplicate = [
                    'id' => (int) $selected->id,
                    'name' => (string) $selected->name,
                    'type' => $selected->type?->value ?? (string) $selected->type,
                    'address' => $selected->address,
                    'contact_count' => (int) $selected->contacts_count,
                ];

                try {
                    $preview = $this->merges->preview((int) $client->id, (int) $selected->id)->toArray();
                } catch (InvalidMergeException $exception) {
                    $mergeError = $exception->getMessage();
                }
            }
        }

        return Inertia::render('Clients/Merge', [
            'primary' => [
                'id' => (int) $client->id,
                'name' => (string) $client->name,
                'type' => $client->type?->value ?? (string) $client->type,
                'address' => $client->address,
            ],
            'candidates' => $candidates,
            'duplicate' => $duplicate,
            'preview' => $preview,
            'mergeError' => $mergeError,
        ]);
    }

    public function store(MergeClientRequest $request, Client $client): RedirectResponse
    {
        $duplicate = Client::query()->findOrFail((int) $request->validated()['duplicate_id']);
        $this->policy->merge($request->user(), $client, $duplicate)->authorize();

        try {
            $this->merges->merge((int) $client->id, (int) $duplicate->id, (string) $request->user()->email);
        } catch (InvalidMergeException $exception) {
            return back()->withErrors(['merge' => $exception->getMessage()])->withInput();
        }

        return redirect()
            ->route('clients.show', $client)
            ->with('status', 'Klien duplikat berhasil digabungkan.');
    }

    public function mark(MergeClientRequest $request, Client $client): RedirectResponse
    {
        $duplicate = Client::query()->findOrFail((int) $request->validated()['duplicate_id']);
        $this->policy->markSuspect($request->user(), $client, $duplicate)->authorize();

        try {
            $this->merges->markSuspect((int) $client->id, (int) $duplicate->id, (string) $request->user()->email);
        } catch (InvalidMergeException $exception) {
            return back()->withErrors(['merge' => $exception->getMessage()])->withInput();
        }

        return back()->with('status', 'Pasangan klien ditandai untuk ditinjau (kasus K5).');
    }
}
