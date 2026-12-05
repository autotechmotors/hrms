<?php

namespace App\Http\Controllers\Employees;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\Employee;
use App\Services\Employees\OrgChartBuilder;
use App\Services\Workspace;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

class OrgChartController extends Controller
{
    public function __construct(private readonly OrgChartBuilder $chart) {}

    public function index(Request $request): View|Response
    {
        abort_unless($request->user()->hasPermission('org_chart.view'), 403);
        $user = $request->user();
        $companyId = app(Workspace::class)->company($user)?->id;
        $departmentId = $request->filled('department_id') ? (int) $request->input('department_id') : null;

        $chart = $this->chart->for($user, $departmentId);

        if ($request->boolean('partial') || $request->ajax()) {
            return response()->view('employees.partials.org-chart-canvas', [
                'roots' => $chart['roots'],
                'total' => $chart['total'],
            ]);
        }

        return view('employees.org-chart', [
            'roots' => $chart['roots'],
            'total' => $chart['total'],
            'departments' => Department::query()
                ->visibleTo($user)
                ->when($companyId, fn ($query) => $query->where('company_id', $companyId))
                ->where('is_active', true)
                ->orderBy('name')
                ->get(),
            'departmentId' => $departmentId,
            'canCreate' => $user->hasPermission('employees.create'),
        ]);
    }
}
