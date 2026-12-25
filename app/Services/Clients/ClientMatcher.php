<?php

namespace App\Services\Clients;

use App\Enums\ClientType;
use App\Models\Client;
use App\Models\Contact;
use App\Models\ContactAlias;

final class ClientMatcher
{
    public function __construct(
        private readonly PhoneNormalizer $phones = new PhoneNormalizer,
    ) {}

    public function match(AiClientRef $ref, MatchContext $ctx = new MatchContext): MatchResult
    {
        $lookupNames = $this->lookupNames($ref, $ctx);

        if ($lookupNames !== []) {
            $aliasMatches = $this->matchAliases($lookupNames);

            if ($aliasMatches !== null) {
                return $aliasMatches;
            }

            $nameMatches = $this->matchClientNames($lookupNames);

            if ($nameMatches !== null) {
                return $nameMatches;
            }
        }

        $phone = $this->phones->normalize($ref->phone ?? $ctx->phone);

        if ($phone !== null) {
            $phoneMatches = $this->matchPhones($phone);

            if ($phoneMatches !== null) {
                return $phoneMatches;
            }
        }

        return MatchResult::tidakDikenal();
    }

    /**
     * @return list<array{name: string, fromPlaceholder: bool}>
     */
    private function lookupNames(AiClientRef $ref, MatchContext $ctx): array
    {
        $lookup = [];
        $seen = [];
        $placeholder = trim((string) $ref->placeholder);
        $mapped = null;

        if ($placeholder !== '' && array_key_exists($placeholder, $ctx->placeholderNames)) {
            $mapped = trim((string) $ctx->placeholderNames[$placeholder]);
        } elseif ($placeholder !== '' && ! $this->looksLikePlaceholder($placeholder)) {
            $mapped = $placeholder;
        }

        if ($mapped !== null && $mapped !== '') {
            $key = $this->normalizeName($mapped);

            if ($key !== '') {
                $seen[$key] = true;
                $lookup[] = ['name' => $mapped, 'fromPlaceholder' => true];
            }
        }

        $raw = trim((string) $ref->namaMentah);

        if ($raw !== '') {
            $key = $this->normalizeName($raw);

            if ($key !== '' && ! isset($seen[$key])) {
                $seen[$key] = true;
                $lookup[] = ['name' => $raw, 'fromPlaceholder' => false];
            }
        }

        return $lookup;
    }

    /**
     * @param  list<array{name: string, fromPlaceholder: bool}>  $lookupNames
     */
    private function matchAliases(array $lookupNames): ?MatchResult
    {
        $wanted = [];

        foreach ($lookupNames as $lookup) {
            $wanted[$this->normalizeName($lookup['name'])] = $lookup['fromPlaceholder'];
        }

        $aliases = ContactAlias::query()
            ->with(['contact.clients'])
            ->orderBy('id')
            ->get();

        $candidates = [];
        $forceChoice = false;
        $via = null;

        foreach ($aliases as $alias) {
            $key = $this->normalizeName($alias->alias);

            if (! array_key_exists($key, $wanted)) {
                continue;
            }

            $contact = $alias->contact;

            if (! $contact instanceof Contact) {
                continue;
            }

            $added = $this->addContactCandidates($candidates, $contact, $forceChoice);

            if ($added > 0) {
                if ($via === null) {
                    $via = $wanted[$key] ? MatchResult::VIA_PLACEHOLDER : MatchResult::VIA_ALIAS;
                } elseif ($wanted[$key]) {
                    $via = MatchResult::VIA_PLACEHOLDER;
                }
            }
        }

        if ($candidates === []) {
            return null;
        }

        return $this->buildResult($candidates, $via ?? MatchResult::VIA_ALIAS, $forceChoice, false);
    }

    /**
     * @param  list<array{name: string, fromPlaceholder: bool}>  $lookupNames
     */
    private function matchClientNames(array $lookupNames): ?MatchResult
    {
        $wanted = [];

        foreach ($lookupNames as $lookup) {
            $wanted[$this->normalizeName($lookup['name'])] = $lookup['fromPlaceholder'];
        }

        $clients = Client::query()->orderBy('id')->get();
        $candidates = [];
        $via = null;

        foreach ($clients as $client) {
            $key = $this->normalizeName($client->name);

            if (! array_key_exists($key, $wanted)) {
                continue;
            }

            $primary = $this->resolvePrimary($client);

            if ($primary === null) {
                continue;
            }

            $this->addCandidate($candidates, $primary, null);

            if ($via === null) {
                $via = $wanted[$key] ? MatchResult::VIA_PLACEHOLDER : MatchResult::VIA_NAMA_KLIEN;
            } elseif ($wanted[$key]) {
                $via = MatchResult::VIA_PLACEHOLDER;
            }
        }

        if ($candidates === []) {
            return null;
        }

        return $this->buildResult($candidates, $via ?? MatchResult::VIA_NAMA_KLIEN, false, false);
    }

    private function matchPhones(string $phone): ?MatchResult
    {
        $contacts = Contact::query()
            ->whereNotNull('phone')
            ->with(['clients'])
            ->orderBy('id')
            ->get();

        $candidates = [];
        $forceChoice = false;

        foreach ($contacts as $contact) {
            if (! $this->phones->equals($contact->phone, $phone)) {
                continue;
            }

            $this->addContactCandidates($candidates, $contact, $forceChoice);
        }

        if ($candidates === []) {
            return null;
        }

        return $this->buildResult($candidates, MatchResult::VIA_NOMOR, $forceChoice, true);
    }

    /**
     * @param  array<int, array{clientId: int, label: string, contactId: int|null, type: string}>  $candidates
     */
    private function addContactCandidates(array &$candidates, Contact $contact, bool &$forceChoice): int
    {
        $linked = $contact->clients;
        $types = [];
        $before = count($candidates);

        foreach ($linked as $client) {
            if ($client->archived_at !== null) {
                continue;
            }

            $types[$client->type->value] = true;
            $primary = $this->resolvePrimary($client);

            if ($primary === null) {
                continue;
            }

            $this->addCandidate($candidates, $primary, (int) $contact->id);
        }

        if (isset($types[ClientType::Instansi->value], $types[ClientType::Perorangan->value])) {
            $forceChoice = true;
        }

        return count($candidates) - $before;
    }

    /**
     * @param  array<int, array{clientId: int, label: string, contactId: int|null, type: string}>  $candidates
     */
    private function addCandidate(array &$candidates, Client $client, ?int $contactId): void
    {
        $id = (int) $client->id;

        if (! isset($candidates[$id])) {
            $candidates[$id] = [
                'clientId' => $id,
                'label' => $this->labelFor($client),
                'contactId' => $contactId,
                'type' => $client->type->value,
            ];
        } elseif ($candidates[$id]['contactId'] === null && $contactId !== null) {
            $candidates[$id]['contactId'] = $contactId;
        }
    }

    /**
     * @param  array<int, array{clientId: int, label: string, contactId: int|null, type: string}>  $candidates
     */
    private function buildResult(array $candidates, string $via, bool $forceChoice, bool $phoneMatch): MatchResult
    {
        ksort($candidates);
        $candidates = array_values($candidates);

        $publicCandidates = array_map(
            static fn (array $candidate): array => [
                'clientId' => $candidate['clientId'],
                'label' => $candidate['label'],
            ],
            $candidates,
        );

        $contactId = $candidates[0]['contactId'] ?? null;

        if (count($candidates) === 1 && ! $forceChoice) {
            $only = $candidates[0];

            if (! ($phoneMatch && $only['type'] === ClientType::Instansi->value)) {
                return new MatchResult(
                    MatchResult::STATUS_COCOK,
                    $only['clientId'],
                    $contactId,
                    $publicCandidates,
                    $via,
                );
            }
        }

        return new MatchResult(
            MatchResult::STATUS_PERLU_PILIHAN,
            null,
            $contactId,
            $publicCandidates,
            $via,
        );
    }

    private function resolvePrimary(Client $client): ?Client
    {
        $current = $client;
        $seen = [];

        while (true) {
            if ($current->archived_at !== null) {
                return null;
            }

            if ($current->merged_into_id === null) {
                return $current;
            }

            $id = (int) $current->id;

            if (isset($seen[$id])) {
                return null;
            }

            $seen[$id] = true;
            $next = Client::query()->find($current->merged_into_id);

            if (! $next instanceof Client) {
                return null;
            }

            $current = $next;
        }
    }

    private function labelFor(Client $client): string
    {
        return $client->type === ClientType::Instansi
            ? 'Instansi '.$client->name
            : $client->name;
    }

    private function looksLikePlaceholder(string $value): bool
    {
        return preg_match('/^(?:TEKNISI|KLIEN(?:-DIKENAL)?-\d+)$/u', trim($value)) === 1;
    }

    private function normalizeName(string $name): string
    {
        $trimmed = preg_replace('/^[\p{P}\p{S}\s]+|[\p{P}\p{S}\s]+$/u', '', $name) ?? $name;
        $collapsed = preg_replace('/\s+/u', ' ', $trimmed) ?? $trimmed;

        return mb_strtolower($collapsed, 'UTF-8');
    }
}
