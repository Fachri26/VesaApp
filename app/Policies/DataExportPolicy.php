<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Auth\Access\Response;

class DataExportPolicy extends BasePolicy
{
    public function viewAny(User $user): Response
    {
        return $this->allowAdmin($user);
    }

    public function create(User $user, mixed $model = null): Response
    {
        return $this->allowAdmin($user);
    }

    public function download(User $user, mixed $subject = null): Response
    {
        return $this->allowAdmin($user);
    }

    public function delete(User $user, mixed $model = null): Response
    {
        return $this->allowAdmin($user);
    }
}
