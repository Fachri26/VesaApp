<?php

namespace App\Services\Clients;

use App\Models\Client;
use App\Models\Contact;
use App\Models\ContactAlias;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class ClientService
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{search?: string|null, type?: string|null, status?: string|null}  $filters
     */
    public function searchClients(array $filters, int $perPage = 15): LengthAwarePaginator
    {
        $search = trim((string) ($filters['search'] ?? ''));
        $type = (string) ($filters['type'] ?? 'semua');
        $status = (string) ($filters['status'] ?? 'aktif');

        $query = Client::query()
            ->with(['contacts.aliases', 'mergedInto:id,name'])
            ->when($status === 'aktif', function ($query): void {
                $query->whereNull('archived_at')->whereNull('merged_into_id');
            })
            ->when($status === 'arsip', function ($query): void {
                $query->whereNotNull('archived_at')->whereNull('merged_into_id');
            })
            ->when($type !== 'semua' && $type !== '', function ($query) use ($type): void {
                $query->where('type', $type);
            })
            ->when($search !== '', function ($query) use ($search): void {
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';

                $query->where(function ($inner) use ($like): void {
                    $inner->whereRaw('name ILIKE ?', [$like])
                        ->orWhereHas('contacts', function ($contactQuery) use ($like): void {
                            $contactQuery->whereRaw('name ILIKE ?', [$like])
                                ->orWhereRaw('phone ILIKE ?', [$like])
                                ->orWhereHas('aliases', function ($aliasQuery) use ($like): void {
                                    $aliasQuery->whereRaw('alias ILIKE ?', [$like]);
                                });
                        });
                });
            })
            ->orderByDesc('updated_at')
            ->orderByDesc('id');

        return $query->paginate($perPage)->withQueryString();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createClient(array $data, User $actor): Client
    {
        return DB::transaction(function () use ($data, $actor): Client {
            $client = Client::query()->create($this->clientAttributes($data));

            $this->audit->log(
                $actor->email,
                'create',
                ['after' => $this->clientAuditFields($client)],
                'client',
                $client->id,
            );

            return $client;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateClient(Client $client, array $data, User $actor): Client
    {
        return DB::transaction(function () use ($client, $data, $actor): Client {
            $before = $this->clientAuditFields($client);
            $client->fill($this->clientAttributes($data));
            $changes = $this->diff($before, $this->clientAuditFields($client));
            $client->save();

            $this->audit->log($actor->email, 'update', $changes, 'client', $client->id);

            return $client;
        });
    }

    public function archiveClient(Client $client, User $actor): Client
    {
        return DB::transaction(function () use ($client, $actor): Client {
            $old = $client->archived_at?->toIso8601String();
            $client->archived_at = now('UTC');
            $client->save();

            $this->audit->log(
                $actor->email,
                'archive',
                ['archived_at' => ['old' => $old, 'new' => $client->archived_at->toIso8601String()]],
                'client',
                $client->id,
            );

            return $client;
        });
    }

    /**
     * Hapus permanen bila tidak berriwayat; bila berriwayat hanya arsipkan.
     *
     * @return 'deleted'|'archived'
     */
    public function deleteOrArchiveClient(Client $client, User $actor): string
    {
        if ($this->clientHasHistory($client)) {
            if ($client->archived_at === null) {
                $this->archiveClient($client, $actor);
            }

            return 'archived';
        }

        DB::transaction(function () use ($client, $actor): void {
            $before = $this->clientAuditFields($client);
            $client->delete();

            $this->audit->log($actor->email, 'delete', ['before' => $before], 'client', $client->id);
        });

        return 'deleted';
    }

    public function clientHasHistory(Client $client): bool
    {
        if ($client->schedules()->withTrashed()->exists()) {
            return true;
        }

        if (Schema::hasTable('documents')) {
            $documents = DB::table('documents')->where('client_id', $client->id);

            if (Schema::hasColumn('documents', 'deleted_at')) {
                // Termasuk dokumen yang soft-deleted sebagai riwayat.
            }

            if ($documents->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createContact(array $data, User $actor, ?Client $client = null): Contact
    {
        return DB::transaction(function () use ($data, $actor, $client): Contact {
            $contact = Contact::query()->create([
                'name' => trim((string) $data['name']),
                'phone' => $this->nullableString($data['phone'] ?? null),
                'notes' => $this->nullableString($data['notes'] ?? null),
            ]);

            if ($client !== null) {
                $client->contacts()->syncWithoutDetaching([$contact->id]);
            }

            $this->audit->log(
                $actor->email,
                'create',
                ['after' => $this->contactAuditFields($contact) + ['client_id' => $client?->id]],
                'contact',
                $contact->id,
            );

            return $contact;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateContact(Contact $contact, array $data, User $actor): Contact
    {
        return DB::transaction(function () use ($contact, $data, $actor): Contact {
            $before = $this->contactAuditFields($contact);
            $contact->fill([
                'name' => trim((string) $data['name']),
                'phone' => $this->nullableString($data['phone'] ?? null),
                'notes' => $this->nullableString($data['notes'] ?? null),
            ]);
            $changes = $this->diff($before, $this->contactAuditFields($contact));
            $contact->save();

            $this->audit->log($actor->email, 'update', $changes, 'contact', $contact->id);

            return $contact;
        });
    }

    public function deleteContact(Contact $contact, User $actor): void
    {
        DB::transaction(function () use ($contact, $actor): void {
            $before = $this->contactAuditFields($contact);
            $clientIds = $contact->clients()->pluck('clients.id')->all();
            $contact->clients()->detach();
            $contact->delete();

            $this->audit->log(
                $actor->email,
                'delete',
                ['before' => $before + ['client_ids' => $clientIds]],
                'contact',
                $contact->id,
            );
        });
    }

    public function attachContact(Client $client, Contact $contact, User $actor): void
    {
        if ($client->contacts()->where('contacts.id', $contact->id)->exists()) {
            return;
        }

        DB::transaction(function () use ($client, $contact, $actor): void {
            $client->contacts()->attach($contact->id);

            $this->audit->log(
                $actor->email,
                'attach',
                ['contact_id' => $contact->id],
                'client',
                $client->id,
            );
        });
    }

    public function detachContact(Client $client, Contact $contact, User $actor): void
    {
        if (! $client->contacts()->where('contacts.id', $contact->id)->exists()) {
            return;
        }

        DB::transaction(function () use ($client, $contact, $actor): void {
            $client->contacts()->detach($contact->id);

            $this->audit->log(
                $actor->email,
                'detach',
                ['contact_id' => $contact->id],
                'client',
                $client->id,
            );
        });
    }

    public function addAlias(Contact $contact, string $alias, User $actor): ContactAlias
    {
        $clean = trim($alias);

        if ($clean === '') {
            throw ValidationException::withMessages(['alias' => 'Alias wajib diisi.']);
        }

        if ($contact->aliases()->whereRaw('LOWER(alias) = ?', [strtolower($clean)])->exists()) {
            throw ValidationException::withMessages(['alias' => 'Alias sudah ada pada kontak ini.']);
        }

        return DB::transaction(function () use ($contact, $clean, $actor): ContactAlias {
            $created = $contact->aliases()->create(['alias' => $clean]);

            $this->audit->log(
                $actor->email,
                'alias_add',
                ['alias' => $clean],
                'contact',
                $contact->id,
            );

            return $created;
        });
    }

    public function removeAlias(Contact $contact, ContactAlias $alias, User $actor): void
    {
        if ($alias->contact_id !== $contact->id) {
            abort(404);
        }

        DB::transaction(function () use ($contact, $alias, $actor): void {
            $value = $alias->alias;
            $alias->delete();

            $this->audit->log(
                $actor->email,
                'alias_remove',
                ['alias' => $value],
                'contact',
                $contact->id,
            );
        });
    }

    public function maskPhone(?string $phone): ?string
    {
        if ($phone === null || trim($phone) === '') {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        if (strlen($digits) <= 4) {
            return '****';
        }

        return '****'.substr($digits, -4);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function clientAttributes(array $data): array
    {
        return [
            'type' => (string) $data['type'],
            'name' => trim((string) $data['name']),
            'address' => $this->nullableString($data['address'] ?? null),
            'notes' => $this->nullableString($data['notes'] ?? null),
            'default_due_days' => $data['default_due_days'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function clientAuditFields(Client $client): array
    {
        return [
            'type' => $client->type?->value ?? $client->type,
            'name' => $client->name,
            'address' => $client->address,
            'notes' => $client->notes,
            'default_due_days' => $client->default_due_days,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function contactAuditFields(Contact $contact): array
    {
        return [
            'name' => $contact->name,
            'phone' => $this->maskPhone($contact->phone),
            'notes' => $contact->notes,
        ];
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array<string, array{old: mixed, new: mixed}>
     */
    private function diff(array $before, array $after): array
    {
        $changes = [];

        foreach ($after as $key => $value) {
            if (($before[$key] ?? null) !== $value) {
                $changes[$key] = ['old' => $before[$key] ?? null, 'new' => $value];
            }
        }

        return $changes;
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
