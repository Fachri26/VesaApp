<?php

namespace App\Support;

use App\Models\User;

final class AdminAccess
{
    /**
     * Peran yang boleh membuka halaman admin.
     *
     * `developer` hanya diizinkan di lingkungan lokal atau saat flag pengujian aktif,
     * dan tidak pernah di produksi.
     *
     * @return list<string>
     */
    public function allowedRoles(): array
    {
        $roles = array_values(array_filter(
            (array) config('auth.admin.allowed_roles', ['admin']),
            static fn (mixed $role): bool => is_string($role) && $role !== '',
        ));

        if (app()->isProduction()) {
            return array_values(array_diff($roles, ['developer']));
        }

        $developerAllowed = app()->isLocal()
            || (app()->environment('testing') && (bool) config('auth.admin.developer_allowed_in_testing', false));

        if (! $developerAllowed) {
            $roles = array_diff($roles, ['developer']);
        }

        return array_values($roles);
    }

    public function allows(?User $user): bool
    {
        return $user instanceof User && in_array($user->role, $this->allowedRoles(), true);
    }
}
