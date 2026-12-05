<?php

namespace App\Policies;

use App\Models\User;

class UserPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('employees.view');
    }

    public function view(User $user, User $model): bool
    {
        return $user->hasPermission('employees.view')
            || $user->id === $model->id;
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('employees.create');
    }

    public function update(User $user, User $model): bool
    {
        return $user->hasPermission('employees.edit')
            || $user->id === $model->id;
    }

    public function delete(User $user, User $model): bool
    {
        return $user->hasPermission('employees.delete')
            && $user->id !== $model->id;
    }
}
