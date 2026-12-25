<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Contact;
use App\Services\Clients\ClientService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ClientContactController extends Controller
{
    public function __construct(
        private readonly ClientService $clients,
    ) {}

    public function attach(Request $request, Client $client, Contact $contact): RedirectResponse
    {
        Gate::authorize('update', $client);

        $this->clients->attachContact($client, $contact, $request->user());

        return redirect()
            ->route('clients.show', $client)
            ->with('status', 'Kontak ditautkan ke klien.');
    }

    public function detach(Request $request, Client $client, Contact $contact): RedirectResponse
    {
        Gate::authorize('update', $client);

        $this->clients->detachContact($client, $contact, $request->user());

        return redirect()
            ->route('clients.show', $client)
            ->with('status', 'Kontak dilepas dari klien.');
    }
}
