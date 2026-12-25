<?php

namespace App\Policies;

use App\Models\Client;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class ClientPolicy extends BasePolicy
{
    public function viewAny(User $user): Response
    {
        return $this->allowAdmin($user);
    }

    public function view(User $user, mixed $model): Response
    {
        return $this->allowAdmin($user);
    }

    public function create(User $user): Response
    {
        return $this->allowAdmin($user);
    }

    public function update(User $user, mixed $model): Response
    {
        return $this->allowAdmin($user);
    }

    public function delete(User $user, mixed $model): Response
    {
        return $this->allowAdmin($user);
    }

    public function archive(User $user, Client $client): Response
    {
        return $this->allowAdmin($user);
    }
}
