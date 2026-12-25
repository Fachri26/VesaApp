<?php

namespace App\Policies;

use App\Models\Document;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class DocumentPolicy extends BasePolicy
{
    public function viewAny(User $user): Response
    {
        return $this->allowAdmin($user);
    }

    public function view(User $user, mixed $model): Response
    {
        return $this->allowAdmin($user);
    }

    public function create(User $user): Response
    {
        return $this->allowAdmin($user);
    }

    public function update(User $user, mixed $model): Response
    {
        return $this->allowAdmin($user);
    }

    public function delete(User $user, mixed $model): Response
    {
        return $this->allowAdmin($user);
    }

    public function convertQuote(User $user, Document $document): Response
    {
        return $this->allowAdmin($user);
    }

    public function finalize(User $user, Document $document): Response
    {
        return $this->allowAdmin($user);
    }

    public function download(User $user, Document $document): Response
    {
        return $this->allowAdmin($user);
    }

    public function unlock(User $user, Document $document): Response
    {
        return $this->allowAdmin($user);
    }

    public function replace(User $user, Document $document): Response
    {
        return $this->allowAdmin($user);
    }
}
