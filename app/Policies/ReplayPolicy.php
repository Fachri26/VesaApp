<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Auth\Access\Response;

class ReplayPolicy extends BasePolicy
{
    public function preview(User $user, mixed $subject = null): Response
    {
        return $this->allowAdmin($user);
    }

    public function apply(User $user, mixed $subject = null): Response
    {
        return $this->allowAdmin($user);
    }
}
