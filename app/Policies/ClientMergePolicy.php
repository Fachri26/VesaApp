<?php

namespace App\Policies;

use App\Models\Client;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class ClientMergePolicy extends BasePolicy
{
    public function preview(User $user, Client $primary, ?Client $duplicate = null): Response
    {
        return $this->allowAdmin($user);
    }

    public function merge(User $user, Client $primary, ?Client $duplicate = null): Response
    {
        return $this->allowAdmin($user);
    }

    public function markSuspect(User $user, Client $primary, ?Client $duplicate = null): Response
    {
        return $this->allowAdmin($user);
    }
}
