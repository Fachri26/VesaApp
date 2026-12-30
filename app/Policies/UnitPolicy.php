<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Auth\Access\Response;

class UnitPolicy extends BasePolicy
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

    public function storeNote(User $user, mixed $model): Response
    {
        return $this->allowAdmin($user);
    }

    public function transition(User $user, mixed $model): Response
    {
        return $this->allowAdmin($user);
    }

    public function approve(User $user, mixed $model): Response
    {
        return $this->allowAdmin($user);
    }
}
