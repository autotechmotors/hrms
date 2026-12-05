<?php

namespace App\Policies;

use App\Models\Company;
use App\Models\User;
use App\Services\AccessScope;

class CompanyPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('settings.manage');
    }

    public function view(User $user, Company $company): bool
    {
        return $user->hasPermission('settings.manage')
            && app(AccessScope::class)->canAccessCompany($user, (int) $company->id);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('settings.manage');
    }

    public function update(User $user, Company $company): bool
    {
        return $this->view($user, $company);
    }

    public function delete(User $user, Company $company): bool
    {
        return $this->view($user, $company);
    }
}
