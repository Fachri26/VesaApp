<?php

namespace App\Policies;

use App\Enums\DocumentStatus;
use App\Models\AccessToken;
use App\Models\Client;
use App\Models\Document;
use App\Models\User;
use App\Services\Clients\ClientMergeService;
use Illuminate\Auth\Access\Response;

class PortalPolicy extends BasePolicy
{
    private const HIDDEN_DOCUMENT_STATUSES = [
        DocumentStatus::Draft->value,
        DocumentStatus::Dibatalkan->value,
        DocumentStatus::Ditolak->value,
        DocumentStatus::Kedaluwarsa->value,
    ];

    public function issue(User $user, mixed $subject): Response
    {
        return $this->allowAdmin($user);
    }

    public function revoke(User $user, AccessToken $token): Response
    {
        return $this->allowAdmin($user);
    }

    public function viewDocument(AccessToken $token, Document $document): Response
    {
        if (! $token->isActive()) {
            return Response::deny();
        }

        $number = $document->number;

        if (! is_string($number) || trim($number) === '') {
            return Response::deny();
        }

        $status = $document->status?->value ?? (string) $document->status;

        if (in_array($status, self::HIDDEN_DOCUMENT_STATUSES, true)) {
            return Response::deny();
        }

        $clientId = $this->subjectClientId($token);

        if ($clientId === null) {
            return Response::deny();
        }

        $client = Client::query()->find($clientId);

        if (! $client instanceof Client) {
            return Response::deny();
        }

        $allowedClientIds = app(ClientMergeService::class)->historyClientIds($client);

        if (! in_array((int) $document->client_id, $allowedClientIds, true)) {
            return Response::deny();
        }

        return Response::allow();
    }

    private function subjectClientId(AccessToken $token): ?int
    {
        if ($token->unit_id !== null) {
            $unit = $token->unit()->first(['id', 'client_id']);

            return $unit?->client_id !== null ? (int) $unit->client_id : null;
        }

        if ($token->schedule_id !== null) {
            $schedule = $token->schedule()->first(['id', 'client_id']);

            return $schedule?->client_id !== null ? (int) $schedule->client_id : null;
        }

        return null;
    }
}
