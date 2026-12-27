<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Auth\Access\Response;

class ReceivablePolicy extends BasePolicy
{
    public function viewAny(User $user): Response
    {
        return $this->allowAdmin($user);
    }
}
