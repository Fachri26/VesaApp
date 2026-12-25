<?php

namespace App\Policies;

use App\Models\ConflictCase;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class ConflictCasePolicy extends BasePolicy
{
    public function viewAny(User $user): Response
    {
        return $this->allowAdmin($user);
    }

    public function view(User $user, mixed $model): Response
    {
        return $this->allowAdmin($user);
    }

    public function resolve(User $user, ConflictCase $case): Response
    {
        return $this->allowAdmin($user);
    }
}
