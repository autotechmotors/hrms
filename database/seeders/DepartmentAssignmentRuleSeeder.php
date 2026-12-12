<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Services\Employees\DepartmentAssignmentService;
use Illuminate\Database\Seeder;

class DepartmentAssignmentRuleSeeder extends Seeder
{
    public function run(): void
    {
        $service = app(DepartmentAssignmentService::class);
        Company::query()->orderBy('id')->each(function (Company $company) use ($service): void {
            $service->bootstrapDefaultsForCompany((int) $company->id);
        });
    }
}
