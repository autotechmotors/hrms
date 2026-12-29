<?php

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Operations\Concerns\UsesWorkspace;
use App\Models\Company;
use App\Models\Department;
use App\Models\SalarySheet;
use App\Services\Operations\SalarySlipBuilder;
use App\Services\Operations\SalarySlipExporter;
use App\Support\PayAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SalarySlipController extends Controller
{
    use UsesWorkspace;

    public function __construct(
        private readonly SalarySlipBuilder $builder,
        private readonly SalarySlipExporter $exporter,
    ) {}

    public function index(Request $request): View
    {
        $this->authorizeAny('salary_slips.view', 'salary_slips.export', 'salary.manage', 'salary.decide');
        $user = $request->user();
        $selfOnly = PayAccess::selfSalary($user);

        if ($selfOnly) {
            abort_unless(PayAccess::ownEmployeeId($user), 403);
        }

        $departments = $this->builder->departments($user);
        $selectedDepartment = $selfOnly
            ? (int) ($departments->first()->id ?? 0)
            : (int) $request->input('department_id', $departments->first()?->id ?? 0);

        // Opened from a salary sheet: pick that sheet's month and people.
        $fromSheet = (int) $request->input('salary_sheet_id', 0) > 0
            ? SalarySheet::query()->where('company_id', $this->companyId())
                ->whereIn('status', ['approved', 'pending'])
                ->find((int) $request->input('salary_sheet_id'))
            : null;
        $sheetPeople = [];
        if ($fromSheet) {
            $request->merge(['month' => $fromSheet->starts_on->format('Y-m'), 'mode' => 'single']);
            if (! $selfOnly) {
                $sheetPeople = $fromSheet->lines()->pluck('employee_id')->map(fn ($id) => (int) $id)->all();
                $selectedDepartment = $fromSheet->department_id && $departments->contains('id', $fromSheet->department_id)
                    ? (int) $fromSheet->department_id
                    : 0;
            }
        }

        if (! $selfOnly && $selectedDepartment > 0) {
            abort_unless(Department::query()->visibleTo($user)->whereKey($selectedDepartment)->exists(), 403);
        }

        $mode = $request->input('mode') === 'multi' ? 'multi' : 'single';
        $month = (string) $request->input('month', now()->format('Y-m'));
        $toMonth = (string) $request->input('to_month', now()->format('Y-m'));
        $fromMonth = (string) $request->input('from_month', now()->startOfMonth()->subMonthsNoOverflow(11)->format('Y-m'));
        $sourceMode = (string) $request->input('source_mode', 'auto');
        $paymentMode = (string) $request->input('payment_mode', 'auto');
        $includeBlocked = $request->boolean('include_blocked', false);
        $letterhead = $request->has('letterhead') ? $request->boolean('letterhead') : true;

        $people = $this->builder->peoplePicker($user, [
            'department_id' => $selectedDepartment,
            'mode' => $mode,
            'month' => $month,
            'from_month' => $fromMonth,
            'to_month' => $toMonth,
            'source_mode' => $sourceMode,
            'include_blocked' => $includeBlocked,
            'q' => $request->input('q', ''),
        ]);

        $requestedEmployeeId = (int) $request->input('employee_id', 0);
        if ($selfOnly) {
            $defaultSelectedIds = $people->pluck('id')->map(fn ($id) => (int) $id)->all();
        } elseif ($sheetPeople !== []) {
            $defaultSelectedIds = $people->whereIn('id', $sheetPeople)->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        } elseif ($requestedEmployeeId > 0 && $people->contains('id', $requestedEmployeeId)) {
            $defaultSelectedIds = [$requestedEmployeeId];
        } else {
            $defaultSelectedIds = $people->take(1)->pluck('id')->map(fn ($id) => (int) $id)->all();
        }

        $previewPayload = $defaultSelectedIds !== []
            ? $this->builder->buildSlips($user, [
                'mode' => $mode,
                'month' => $month,
                'from_month' => $fromMonth,
                'to_month' => $toMonth,
                'source_mode' => $sourceMode,
                'payment_mode' => $paymentMode,
                'letterhead' => $letterhead,
                'include_blocked' => $includeBlocked,
                'department_id' => $selectedDepartment,
                'employee_ids' => $defaultSelectedIds,
            ])
            : ['mode' => $mode, 'months' => $this->builder->resolveMonths(['month' => $month, 'from_month' => $fromMonth, 'to_month' => $toMonth], $mode), 'letterhead' => $letterhead, 'slips' => [], 'stats' => ['total' => 0, 'from_sheets' => 0, 'from_master' => 0, 'net_total' => 0.0]];

        return view('operations.salary-slips.index', [
            'selfOnly' => $selfOnly,
            'departments' => $departments,
            'selectedDepartment' => $selectedDepartment,
            'mode' => $mode,
            'month' => $month,
            'fromMonth' => $fromMonth,
            'toMonth' => $toMonth,
            'sourceMode' => $sourceMode,
            'paymentMode' => $paymentMode,
            'includeBlocked' => $includeBlocked,
            'letterhead' => $letterhead,
            'people' => $people,
            'selectedIds' => $defaultSelectedIds,
            'payload' => $previewPayload,
            'letterheadUrl' => asset('assets/images/autotech-letterhead.png'),
            'company' => Company::query()->find($this->companyId()),
        ]);
    }

    public function people(Request $request): View
    {
        $this->authorizeAny('salary_slips.view', 'salary_slips.export', 'salary.manage', 'salary.decide');
        $user = $request->user();
        $selfOnly = PayAccess::selfSalary($user);
        if ($selfOnly) {
            abort_unless(PayAccess::ownEmployeeId($user), 403);
        }

        $departmentId = (int) $request->input('department_id', 0);
        if (! $selfOnly && $departmentId > 0) {
            abort_unless(Department::query()->visibleTo($user)->whereKey($departmentId)->exists(), 403);
        }

        $people = $this->builder->peoplePicker($user, [
            'department_id' => $departmentId,
            'mode' => $request->input('mode', 'single'),
            'month' => $request->input('month'),
            'from_month' => $request->input('from_month'),
            'to_month' => $request->input('to_month'),
            'source_mode' => $request->input('source_mode', 'auto'),
            'include_blocked' => $request->boolean('include_blocked'),
            'q' => $request->input('q', ''),
        ]);

        $selectedIds = collect((array) $request->input('employee_ids', []))
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->all();

        if ($selfOnly) {
            $selectedIds = $people->pluck('id')->map(fn ($id) => (int) $id)->all();
        }

        return view('operations.salary-slips._people', [
            'people' => $people,
            'selectedIds' => $selectedIds,
            'selfOnly' => $selfOnly,
        ]);
    }

    public function preview(Request $request): JsonResponse
    {
        $this->authorizeAny('salary_slips.view', 'salary_slips.export', 'salary.manage', 'salary.decide');
        $input = $this->validatedInput($request);
        $payload = $this->builder->buildSlips($request->user(), $input);
        $company = Company::query()->find($this->companyId());

        $html = view('operations.salary-slips._preview', [
            'payload' => $payload,
            'letterheadUrl' => asset('assets/images/autotech-letterhead.png'),
            'company' => $company,
            'selfOnly' => PayAccess::selfSalary($request->user()),
        ])->render();

        return response()->json([
            'html' => $html,
            'stats' => $payload['stats'],
        ]);
    }

    public function pdf(Request $request): StreamedResponse|Response
    {
        $this->authorizeAny('salary_slips.export', 'salary.manage', 'salary.decide');
        $input = $this->validatedInput($request);
        $payload = $this->builder->buildSlips($request->user(), $input);
        abort_if($payload['slips'] === [], 422, 'Select at least one employee to generate salary slip.');

        $company = Company::query()->find($this->companyId());

        return $this->exporter->pdf($payload, $company);
    }

    public function excel(Request $request): StreamedResponse
    {
        $this->authorizeAny('salary_slips.export', 'salary.manage', 'salary.decide');
        $input = $this->validatedInput($request);
        $payload = $this->builder->buildSlips($request->user(), $input);
        abort_if($payload['slips'] === [], 422, 'Select at least one employee to export Excel.');

        $company = Company::query()->find($this->companyId());

        return $this->exporter->excel($payload, $company);
    }

    public function docx(Request $request): StreamedResponse
    {
        $this->authorizeAny('salary_slips.export', 'salary.manage', 'salary.decide');
        $input = $this->validatedInput($request);
        $payload = $this->builder->buildSlips($request->user(), $input);
        abort_if($payload['slips'] === [], 422, 'Select at least one employee to export Word.');

        $company = Company::query()->find($this->companyId());

        return $this->exporter->docx($payload, $company);
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedInput(Request $request): array
    {
        $user = $request->user();
        $selfOnly = PayAccess::selfSalary($user);
        if ($selfOnly) {
            abort_unless(PayAccess::ownEmployeeId($user), 403);
        }

        $data = $request->validate([
            'mode' => ['nullable', 'in:single,multi'],
            'department_id' => ['nullable', 'integer'],
            'employee_ids' => ['nullable', 'array'],
            'employee_ids.*' => ['integer'],
            'month' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
            'from_month' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
            'to_month' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
            'source_mode' => ['nullable', 'in:auto,approved_only,sheets_only'],
            'payment_mode' => ['nullable', 'in:auto,transfer,cash,cheque'],
            'pay_date' => ['nullable', 'date'],
            'issue_date' => ['nullable', 'date'],
            'designation' => ['nullable', 'string', 'max:120'],
            'duration_text' => ['nullable', 'string', 'max:120'],
            'letterhead' => ['nullable', 'boolean'],
            'include_blocked' => ['nullable', 'boolean'],
            'overrides' => ['nullable'],
        ]);

        if (! $selfOnly && (int) ($data['department_id'] ?? 0) > 0) {
            abort_unless(
                Department::query()->visibleTo($user)->whereKey((int) $data['department_id'])->exists(),
                403,
            );
        }

        $overrides = [];
        if (isset($data['overrides']) && is_string($data['overrides']) && trim($data['overrides']) !== '') {
            $decoded = json_decode($data['overrides'], true);
            if (is_array($decoded)) {
                $overrides = $decoded;
            }
        } elseif (is_array($data['overrides'] ?? null)) {
            $overrides = $data['overrides'];
        }
        if ($selfOnly) {
            $overrides = [];
            unset($data['designation'], $data['duration_text']);
        }
        $data['overrides'] = $overrides;
        $data['letterhead'] = $request->has('letterhead') ? $request->boolean('letterhead') : true;
        $data['include_blocked'] = $request->boolean('include_blocked', false);

        return $data;
    }
}
