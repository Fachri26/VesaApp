<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Auth\Access\Response;

class DashboardPolicy extends BasePolicy
{
    public function view(User $user, mixed $subject = null): Response
    {
        return $this->allowAdmin($user);
    }
}
