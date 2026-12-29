<?php

namespace App\Http\Controllers\Operations\Concerns;

use App\Models\Employee;
use App\Services\AccessScope;
use App\Services\Workspace;
use Illuminate\Database\Eloquent\Builder;

trait UsesWorkspace
{
    protected function companyId(): int
    {
        $company = app(Workspace::class)->company(request()->user());
        abort_unless($company, 404);

        return (int) $company->id;
    }

    protected function activeEmployees(): Builder
    {
        return Employee::query()
            ->visibleTo(request()->user())
            ->where('company_id', $this->companyId())
            ->where('is_blocked', false)
            ->whereHas('employmentStatus', fn (Builder $query) => $query
                ->where('is_exit', false)
                ->where('is_active', true))
            ->where(function (Builder $query): void {
                $query->whereNull('user_id')
                    ->orWhereHas('user', fn (Builder $user) => $user->where('is_active', true));
            })
            ->orderBy('first_name');
    }

    /**
     * Employee select for create/update “on behalf of” actions.
     * Lists stay on activeEmployees(); this is self + reports unless elevated.
     */
    protected function assignableEmployees(bool $companyWide = false): Builder
    {
        $ids = app(AccessScope::class)->assignableEmployeeIds(request()->user(), $companyWide);

        return $ids === []
            ? $this->activeEmployees()->whereRaw('1 = 0')
            : $this->activeEmployees()->whereIn('id', $ids);
    }

    protected function authorizeAny(string ...$permissions): void
    {
        abort_unless(request()->user()->hasAnyPermission($permissions), 403);
    }

    protected function authorizePayroll(): void
    {
        $this->authorizeAny('salary.manage');
    }

    protected function authorizePayrollApprove(): void
    {
        $this->authorizeAny('salary.decide');
    }

    protected function authorizeDevices(): void
    {
        $this->authorizeAny('devices.manage');
    }

    protected function authorizeDevicesView(): void
    {
        $this->authorizeAny('devices.view', 'devices.manage');
    }

    protected function authorizeBank(): void
    {
        $this->authorizeAny('bank_accounts.manage', 'payments.release');
    }
}
