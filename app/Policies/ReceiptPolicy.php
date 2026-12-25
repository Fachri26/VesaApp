<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Auth\Access\Response;

class ReceiptPolicy extends BasePolicy
{
    public function viewAny(User $user): Response
    {
        return $this->allowAdmin($user);
    }

    public function view(User $user, mixed $receipt): Response
    {
        return $this->allowAdmin($user);
    }

    public function create(User $user): Response
    {
        return $this->allowAdmin($user);
    }

    public function update(User $user, mixed $receipt): Response
    {
        return $this->allowAdmin($user);
    }

    public function delete(User $user, mixed $receipt): Response
    {
        return $this->allowAdmin($user);
    }

    public function finalize(User $user, mixed $receipt): Response
    {
        return $this->allowAdmin($user);
    }

    public function download(User $user, mixed $receipt): Response
    {
        return $this->allowAdmin($user);
    }
}
