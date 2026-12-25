<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\ContactAlias;
use App\Services\Clients\ClientService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ContactAliasController extends Controller
{
    public function __construct(
        private readonly ClientService $clients,
    ) {}

    public function store(Request $request, Contact $contact): RedirectResponse
    {
        Gate::authorize('update', $contact);

        $validated = $request->validate([
            'alias' => ['required', 'string', 'max:255'],
        ]);

        $this->clients->addAlias($contact, $validated['alias'], $request->user());

        return back()->with('status', 'Alias ditambahkan.');
    }

    public function destroy(Request $request, Contact $contact, ContactAlias $alias): RedirectResponse
    {
        Gate::authorize('update', $contact);

        $this->clients->removeAlias($contact, $alias, $request->user());

        return back()->with('status', 'Alias dihapus.');
    }
}
