<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Auth\Access\Response;

class SchedulePolicy extends BasePolicy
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

    public function complete(User $user, mixed $model): Response
    {
        return $this->allowAdmin($user);
    }

    public function cancel(User $user, mixed $model): Response
    {
        return $this->allowAdmin($user);
    }
}
