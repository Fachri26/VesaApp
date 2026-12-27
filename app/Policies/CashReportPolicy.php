<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Auth\Access\Response;

class CashReportPolicy extends BasePolicy
{
    public function view(User $user, mixed $subject = null): Response
    {
        return $this->allowAdmin($user);
    }

    public function export(User $user, mixed $subject = null): Response
    {
        return $this->allowAdmin($user);
    }
}
