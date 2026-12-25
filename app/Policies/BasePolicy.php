<?php

namespace App\Policies;

use App\Models\User;
use App\Support\AdminAccess;
use Illuminate\Auth\Access\Response;

abstract class BasePolicy
{
    public function viewAny(User $user): Response
    {
        return $this->denyDefault();
    }

    public function view(User $user, mixed $model): Response
    {
        return $this->denyDefault();
    }

    public function create(User $user): Response
    {
        return $this->denyDefault();
    }

    public function update(User $user, mixed $model): Response
    {
        return $this->denyDefault();
    }

    public function delete(User $user, mixed $model): Response
    {
        return $this->denyDefault();
    }

    protected function admin(User $user): bool
    {
        return app(AdminAccess::class)->allows($user);
    }

    protected function allowAdmin(User $user): Response
    {
        return $this->admin($user) ? Response::allow() : Response::deny();
    }

    protected function denyDefault(): Response
    {
        return Response::deny('Aksi ini belum diizinkan.');
    }
}
