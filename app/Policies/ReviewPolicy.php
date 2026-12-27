<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Auth\Access\Response;

class ReviewPolicy extends BasePolicy
{
    public function viewAny(User $user): Response
    {
        return $this->allowAdmin($user);
    }

    public function confirm(User $user, mixed $subject = null): Response
    {
        return $this->allowAdmin($user);
    }

    public function update(User $user, mixed $subject = null): Response
    {
        return $this->allowAdmin($user);
    }

    public function delete(User $user, mixed $subject = null): Response
    {
        return $this->allowAdmin($user);
    }

    public function replay(User $user, mixed $subject = null): Response
    {
        return $this->allowAdmin($user);
    }

    public function ignore(User $user, mixed $subject = null): Response
    {
        return $this->allowAdmin($user);
    }

    public function resolveConflict(User $user, mixed $subject = null): Response
    {
        return $this->allowAdmin($user);
    }
}
