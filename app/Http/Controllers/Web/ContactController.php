<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreContactRequest;
use App\Http\Requests\UpdateContactRequest;
use App\Models\Client;
use App\Models\Contact;
use App\Services\Clients\ClientService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ContactController extends Controller
{
    public function __construct(
        private readonly ClientService $clients,
    ) {}

    public function create(Request $request): Response
    {
        Gate::authorize('create', Contact::class);

        $clientContext = null;
        $clientId = $request->query('client_id');

        if (is_numeric($clientId)) {
            $client = Client::query()->find((int) $clientId);
            if ($client !== null) {
                $clientContext = ['id' => $client->id, 'name' => $client->name];
            }
        }

        return Inertia::render('Contacts/Form', [
            'contact' => null,
            'clientContext' => $clientContext,
        ]);
    }

    public function store(StoreContactRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $client = isset($validated['client_id'])
            ? Client::query()->find((int) $validated['client_id'])
            : null;

        $contact = $this->clients->createContact($validated, $request->user(), $client);

        if ($client !== null) {
            return redirect()
                ->route('clients.show', $client)
                ->with('status', 'Kontak berhasil ditambahkan.');
        }

        return redirect()
            ->route('contacts.edit', $contact)
            ->with('status', 'Kontak berhasil ditambahkan.');
    }

    public function edit(Contact $contact): Response
    {
        Gate::authorize('update', $contact);

        $contact->load(['aliases', 'clients:id,name']);

        return Inertia::render('Contacts/Form', [
            'contact' => [
                'id' => $contact->id,
                'name' => $contact->name,
                'phone' => $contact->phone,
                'notes' => $contact->notes,
                'aliases' => $contact->aliases
                    ->map(fn ($alias): array => ['id' => $alias->id, 'alias' => $alias->alias])
                    ->values()
                    ->all(),
                'clients' => $contact->clients
                    ->map(fn (Client $client): array => ['id' => $client->id, 'name' => $client->name])
                    ->values()
                    ->all(),
            ],
            'clientContext' => null,
        ]);
    }

    public function update(UpdateContactRequest $request, Contact $contact): RedirectResponse
    {
        $this->clients->updateContact($contact, $request->validated(), $request->user());

        return redirect()
            ->route('contacts.edit', $contact)
            ->with('status', 'Kontak berhasil diperbarui.');
    }

    public function destroy(Contact $contact): RedirectResponse
    {
        Gate::authorize('delete', $contact);

        $this->clients->deleteContact($contact, request()->user());

        return redirect()
            ->route('clients.index')
            ->with('status', 'Kontak dihapus.');
    }
}
