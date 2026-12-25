<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Auth\Access\Response;

class BusinessProfilePolicy extends BasePolicy
{
    public function view(User $user, mixed $model = null): Response
    {
        return $this->allowAdmin($user);
    }

    public function update(User $user, mixed $model = null): Response
    {
        return $this->allowAdmin($user);
    }

    public function updateAsset(User $user): Response
    {
        return $this->allowAdmin($user);
    }

    public function deleteAsset(User $user): Response
    {
        return $this->allowAdmin($user);
    }
}
