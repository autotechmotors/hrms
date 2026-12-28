<?php

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Operations\Concerns\UsesWorkspace;
use App\Models\Advance;
use App\Models\AttendanceDay;
use App\Models\Department;
use App\Models\Employee;
use App\Models\SalarySheet;
use App\Models\SalarySheetLine;
use App\Models\User;
use App\Notifications\SalarySheetNotice;
use App\Services\AccessScope;
use App\Services\Operations\AdvanceRecoveryService;
use App\Services\Operations\AttendanceCalculator;
use App\Services\Operations\AttendanceListExporter;
use App\Services\Operations\AttendanceSessions;
use App\Services\Operations\PayDayMath;
use App\Services\Operations\PieceSalaryImport;
use App\Services\Operations\SalarySheetBuilder;
use App\Services\Operations\SalarySheetExporter;
use App\Support\PayAccess;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SalarySheetController extends Controller
{
    use UsesWorkspace;

    public function __construct(
        private readonly SalarySheetBuilder $builder,
        private readonly SalarySheetExporter $exporter,
        private readonly AttendanceListExporter $attendanceExporter,
        private readonly PayDayMath $pay,
        private readonly AdvanceRecoveryService $recoveries,
        private readonly PieceSalaryImport $pieceImport,
    ) {}

    public function index(Request $request): View
    {
        $this->authorizeAny('salary.view', 'salary.decide', 'salary.manage');
        $user = $request->user();
        $selfOnly = PayAccess::selfSalary($user);
        $departments = $selfOnly
            ? collect()
            : Department::query()->visibleTo($user)->where('is_active', true)->orderBy('name')->get(['id', 'company_id', 'name', 'code']);

        $hasExplicitInput = $request->has('department_ids') || $request->has('department_id');
        $deptScope = $selfOnly
            ? ['ids' => [], 'all' => false, 'raw' => [], 'departments' => collect(), 'label' => '', 'single' => null]
            : $this->resolveDepartmentScope($request, $departments, ! $hasExplicitInput);
        $selected = (int) ($deptScope['single']?->id ?? ($deptScope['ids'][0] ?? 0));

        $sheets = $this->history($request);
        $canDecide = $user->hasPermission('salary.decide');
        $canDelete = $user->hasPermission('salary.manage');
        if ($request->ajax() || $request->boolean('partial')) {
            return view('operations.salary-sheets._history', [
                'sheets' => $sheets,
                'canDecide' => $canDecide,
                'canDelete' => $canDelete,
                'selfOnly' => $selfOnly,
            ]);
        }

        $starts = (string) $request->input('starts_on', now()->startOfMonth()->toDateString());
        $ends = (string) $request->input('ends_on', now()->endOfMonth()->toDateString());
        [$startDate, $endDate] = $this->resolveRange($starts, $ends);

        $people = (! $selfOnly && $deptScope['ids'] !== [])
            ? $this->peopleFor($request, $deptScope['ids'], $startDate, $endDate)
            : collect();

        return view('operations.salary-sheets.index', [
            'departments' => $departments,
            'selected' => $selected,
            'selectedValues' => $deptScope['raw'],
            'selectedAll' => $deptScope['all'],
            'hasDepartmentSelection' => $deptScope['ids'] !== [],
            'showDepartmentTag' => count($deptScope['ids']) > 1,
            'people' => $people,
            'sheets' => $sheets,
            'canGenerate' => $canDelete,
            'canDecide' => $canDecide,
            'canDelete' => $canDelete,
            'selfOnly' => $selfOnly,
            'starts' => $starts,
            'ends' => $ends,
        ]);
    }

    public function people(Request $request): View
    {
        $this->authorizeAny('salary.manage');
        $departments = Department::query()->visibleTo($request->user())->where('is_active', true)->orderBy('name')->get(['id', 'company_id', 'name', 'code']);
        $deptScope = $this->resolveDepartmentScope($request, $departments, false);
        [$startDate, $endDate] = $this->resolveRange($request->input('starts_on'), $request->input('ends_on'));

        return view('operations.salary-sheets._people', [
            'people' => $deptScope['ids'] !== []
                ? $this->peopleFor($request, $deptScope['ids'], $startDate, $endDate)
                : collect(),
            'hasSelection' => $deptScope['ids'] !== [],
            'showDepartmentTag' => count($deptScope['ids']) > 1,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeAny('salary.manage');
        $data = $request->validate([
            'starts_on' => ['required', 'date'],
            'ends_on' => ['required', 'date', 'after_or_equal:starts_on'],
            'department_id' => ['nullable'],
            'department_ids' => ['nullable'],
            'employee_ids' => ['required', 'array', 'min:1'],
            'employee_ids.*' => ['integer'],
            'piece_amounts' => ['nullable', 'array'],
            'piece_amounts.*' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'overlap_ok' => ['nullable', 'boolean'],
        ]);

        $start = Carbon::parse($data['starts_on'])->startOfDay();
        $end = Carbon::parse($data['ends_on'])->startOfDay();
        if ($end->gt($start->copy()->addDays(30))) {
            return back()->withErrors(['ends_on' => 'Choose 31 days or fewer. One sheet covers one month.'])->withInput();
        }

        $visibleDepartments = Department::query()->visibleTo($request->user())->where('is_active', true)->orderBy('name')->get(['id', 'company_id', 'name', 'code']);
        $deptScope = $this->resolveDepartmentScope($request, $visibleDepartments, false);
        if ($deptScope['ids'] === []) {
            return back()->withErrors(['department_ids' => 'Choose one, multiple, or All Departments.'])->withInput();
        }

        $people = $this->activeEmployees()
            ->whereIn('department_id', $deptScope['ids'])
            ->whereIn('id', $data['employee_ids'])
            ->with('currentSalary')
            ->reorder('employees.employee_code')
            ->get(['employees.id', 'employees.department_id', 'employees.employee_code', 'employees.first_name', 'employees.middle_name', 'employees.last_name', 'employees.salary_type']);

        if ($people->isEmpty()) {
            return back()->withErrors(['employee_ids' => 'Choose at least one person in the selected department(s).'])->withInput();
        }

        $hoursPeople = $people->filter(fn ($person) => $person->isHoursSalary())->values();
        $piecePeople = $people->filter(fn ($person) => $person->isPieceSalary())->values();
        $unsetPeople = $people->reject(fn ($person) => $person->isHoursSalary() || $person->isPieceSalary())->values();

        if ($unsetPeople->isNotEmpty()) {
            $names = $unsetPeople->map(fn ($person) => $person->full_name.' ('.$person->employee_code.')')->implode(', ');

            return back()->withErrors(['employee_ids' => $names.' need a salary type on the employee profile.'])->withInput();
        }

        $errors = [];
        $fieldErrors = [];
        foreach ($hoursPeople as $person) {
            $amount = (float) ($person->currentSalary?->gross_monthly ?? 0);
            if ($amount <= 0) {
                $errors[] = $person->full_name.' ('.$person->employee_code.') needs a monthly salary amount on Hours & pay before generate.';
            }
        }

        $pieceAmounts = $data['piece_amounts'] ?? [];
        $piecePay = [];
        $missingPiece = [];
        foreach ($piecePeople as $person) {
            $id = (int) $person->id;
            $amount = isset($pieceAmounts[$id]) && $pieceAmounts[$id] !== '' ? round((float) $pieceAmounts[$id], 2) : 0.0;
            if ($amount <= 0) {
                $missingPiece[] = $person->full_name.' ('.$person->employee_code.')';
                $fieldErrors['piece_amounts.'.$id] = 'Please add salary first.';
                continue;
            }
            $piecePay[$id] = [
                'amount' => $amount,
            ];
        }
        if ($missingPiece !== []) {
            $errors[] = 'Please add salary first for selected piece-based employee(s): '.implode(', ', $missingPiece).'.';
        }

        if ($errors !== []) {
            return back()->withErrors(array_merge(['employee_ids' => implode(' ', $errors)], $fieldErrors))->withInput();
        }

        $companyId = (int) ($deptScope['departments']->first()?->company_id ?? $this->companyId());
        $allowed = $people->pluck('id')->map(fn ($id) => (int) $id)->all();
        $overlaps = $this->overlappingSheets($companyId, $allowed, $start, $end);
        if ($overlaps->isNotEmpty() && ! $request->boolean('overlap_ok')) {
            $titles = $overlaps->map(fn (SalarySheet $sheet) => $sheet->title.' ('.$sheet->status.', '.$sheet->starts_on->format('d M').'–'.$sheet->ends_on->format('d M Y').')')->implode('; ');

            return back()
                ->withErrors(['overlap' => 'These people already have a pending or approved sheet on overlapping dates: '.$titles.'. Generate anyway only if you mean to keep both.'])
                ->withInput()
                ->with('overlap_sheets', $overlaps->pluck('title')->all());
        }

        $sheet = $this->builder->make(
            $companyId,
            $deptScope['single'] ? (int) $deptScope['single']->id : null,
            $allowed,
            $start->toDateString(),
            $end->toDateString(),
            $request->user()->id,
            $deptScope['label'],
            $piecePay,
        );

        $this->notify($sheet, 'requested', $request->user()->id);

        $status = 'Salary request sent. The accountant can approve it, or reject it with a reason.';

        return redirect()
            ->route('salary-sheets.show', $sheet)
            ->with('status', $status);
    }

    public function attendance(Request $request): View|RedirectResponse
    {
        $payload = $this->attendancePayload($request);
        if ($payload instanceof RedirectResponse) {
            return $payload;
        }

        return view('operations.salary-sheets.attendance', $payload);
    }

    public function attendanceExcel(Request $request): StreamedResponse|RedirectResponse
    {
        $payload = $this->attendancePayload($request);
        if ($payload instanceof RedirectResponse) {
            return $payload;
        }

        return $this->attendanceExporter->excel(
            $payload['departmentLabel'],
            $payload['starts'],
            $payload['ends'],
            $payload['dates'],
            $payload['rows'],
        );
    }

    public function attendancePdf(Request $request): StreamedResponse|Response|RedirectResponse
    {
        $payload = $this->attendancePayload($request);
        if ($payload instanceof RedirectResponse) {
            return $payload;
        }

        return $this->attendanceExporter->pdf(
            $payload['departmentLabel'],
            $payload['starts'],
            $payload['ends'],
            $payload['dates'],
            $payload['rows'],
        );
    }

    public function approve(Request $request, SalarySheet $salarySheet): JsonResponse|RedirectResponse
    {
        return $this->decide($request, $salarySheet, 'approved', null);
    }

    public function reject(Request $request, SalarySheet $salarySheet): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        return $this->decide($request, $salarySheet, 'rejected', trim($data['reason']));
    }

    public function destroy(Request $request, SalarySheet $salarySheet): JsonResponse|RedirectResponse
    {
        $this->authorizeAny('salary.manage', 'salary.manage');
        $this->guard($request, $salarySheet);

        $title = $salarySheet->title;
        $this->recoveries->cancelSheet($salarySheet, $request->user()->id);
        $salarySheet->lines()->delete();
        $salarySheet->delete();

        $message = 'Salary request “'.$title.'” deleted.';
        if ($request->ajax() || $request->expectsJson()) {
            return response()->json(['message' => $message]);
        }

        return redirect()->route('salary-sheets.index')->with('status', $message);
    }

    public function show(Request $request, SalarySheet $salarySheet): View
    {
        $this->authorizeAny('salary.view', 'salary.decide', 'salary.manage');
        $this->guard($request, $salarySheet);

        // Pending sheets re-count day-by-day from live joining/salary/attendance so BJ/NS stay correct.
        if ($salarySheet->isPending() && ! PayAccess::selfSalary($request->user())) {
            $salarySheet = $this->builder->refreshSheet($salarySheet);
        } else {
            $salarySheet->load(['lines.employee.department', 'lines.employee.employeeType', 'department', 'company', 'author', 'decider']);
        }

        $user = $request->user();
        $selfOnly = PayAccess::selfSalary($user);
        if ($selfOnly) {
            $ownId = PayAccess::ownEmployeeId($user);
            abort_unless($ownId, 403);
            $salarySheet->setRelation(
                'lines',
                $salarySheet->lines->where('employee_id', $ownId)->values(),
            );
            abort_if($salarySheet->lines->isEmpty(), 404);
        }

        $canBank = $user->hasPermission('bank.view')
            || $user->hasPermission('bank_accounts.view')
            || $user->hasPermission('bank_accounts.manage')
            || $user->hasPermission('payments.release');

        return view('operations.salary-sheets.show', [
            'sheet' => $salarySheet,
            'canDecide' => ! $selfOnly && $user->hasPermission('salary.decide'),
            'canAdjustNet' => ! $selfOnly && $user->hasPermission('salary.manage'),
            'canEditAdvance' => ! $selfOnly && ($user->hasPermission('salary.manage') || $user->hasPermission('advances.manage')),
            'canDelete' => ! $selfOnly && $user->hasPermission('salary.manage'),
            'canEditPunch' => ! $selfOnly && $user->hasPermission('attendance.edit') && $salarySheet->isPending(),
            'canPrepareBank' => ! $selfOnly && $canBank && $salarySheet->status === 'approved',
            'canExportSheet' => ! $selfOnly,
            'selfOnly' => $selfOnly,
            'stale' => ! $selfOnly && $salarySheet->status === 'approved' ? $this->builder->approvedDrift($salarySheet) : null,
        ]);
    }

    public function excel(Request $request, SalarySheet $salarySheet)
    {
        $this->authorizeAny('salary.view', 'salary.decide', 'salary.manage');
        $this->guard($request, $salarySheet);
        $this->guardCompanyExport($request);

        return $this->exporter->excel($salarySheet);
    }

    public function payoutExcel(Request $request, SalarySheet $salarySheet): StreamedResponse
    {
        $this->authorizeAny('salary.view', 'salary.decide', 'salary.manage');
        $this->guard($request, $salarySheet);
        $this->guardCompanyExport($request);
        abort_unless($salarySheet->status === 'approved', 422, 'Bank payout Excel is available only after the salary sheet is approved.');

        return $this->exporter->payoutExcel($salarySheet);
    }

    public function pdf(Request $request, SalarySheet $salarySheet)
    {
        $this->authorizeAny('salary.view', 'salary.decide', 'salary.manage');
        $this->guard($request, $salarySheet);
        $this->guardCompanyExport($request);

        return $this->exporter->pdf($salarySheet);
    }

    public function lineExcel(Request $request, SalarySheet $salarySheet, SalarySheetLine $line)
    {
        $this->authorizeAny('salary.view', 'salary.decide', 'salary.manage');
        $this->guard($request, $salarySheet);
        abort_unless((int) $line->salary_sheet_id === (int) $salarySheet->id, 404);
        $this->guardOwnLine($request, $line);

        return $this->exporter->excelPerson($salarySheet, $line);
    }

    public function linePdf(Request $request, SalarySheet $salarySheet, SalarySheetLine $line)
    {
        $this->authorizeAny('salary.view', 'salary.decide', 'salary.manage');
        $this->guard($request, $salarySheet);
        abort_unless((int) $line->salary_sheet_id === (int) $salarySheet->id, 404);
        $this->guardOwnLine($request, $line);

        return $this->exporter->pdfPerson($salarySheet, $line);
    }

    public function pieceTemplate(Request $request): StreamedResponse
    {
        $this->authorizeAny('salary.manage');

        return response()->streamDownload(function (): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Employee ID', 'Net Salary']);
            fclose($out);
        }, 'piece-salary-template.csv', [
            'Content-Type' => 'text/csv',
        ]);
    }

    public function pieceImport(Request $request): JsonResponse
    {
        $this->authorizeAny('salary.manage');
        $data = $request->validate([
            'department_id' => ['nullable'],
            'department_ids' => ['nullable'],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['required', 'date', 'after_or_equal:starts_on'],
            'file' => ['required', 'file', 'mimes:xlsx,xls,csv,txt', 'max:5120'],
        ]);

        [$start, $end] = $this->resolveRange($data['starts_on'], $data['ends_on']);
        if (! $start || ! $end) {
            return response()->json(['message' => 'Choose 31 days or fewer. One sheet covers up to 31 days.'], 422);
        }

        $visibleDepartments = Department::query()->visibleTo($request->user())->where('is_active', true)->orderBy('name')->get(['id', 'company_id', 'name', 'code']);
        $deptScope = $this->resolveDepartmentScope($request, $visibleDepartments, false);
        abort_if($deptScope['ids'] === [], 404);

        try {
            $rows = $this->pieceImport->rows($request->file('file'));
        } catch (\Throwable) {
            return response()->json(['message' => 'Could not read this Excel file.'], 422);
        }

        if ($rows === []) {
            return response()->json(['message' => 'The file has no employee rows.'], 422);
        }

        $people = $this->peopleFor($request, $deptScope['ids'], $start, $end);
        $byCode = $people->keyBy(fn (Employee $person) => strtoupper((string) $person->employee_code));
        $byId = $people->keyBy(fn (Employee $person) => (string) $person->id);
        $companyPeople = $this->activeEmployees()
            ->get(['id', 'employee_code', 'department_id', 'salary_type'])
            ->keyBy(fn (Employee $person) => strtoupper((string) $person->employee_code));

        $applied = [];
        $skipped = [];
        foreach ($rows as $row) {
            $code = strtoupper(trim($row['code']));
            if ($code === '') {
                $skipped[] = ['code' => '—', 'reason' => 'Employee ID is missing.'];
                continue;
            }
            if ($row['amount'] === null || $row['amount'] <= 0) {
                $skipped[] = ['code' => $row['code'], 'reason' => 'Net salary must be greater than zero.'];
                continue;
            }

            $person = $byCode->get($code) ?? $byId->get($row['code']);
            if (! $person) {
                $elsewhere = $companyPeople->get($code);
                $reason = $elsewhere
                    ? (! in_array((int) $elsewhere->department_id, $deptScope['ids'], true)
                        ? 'Not in the selected department(s).'
                        : 'This person is not available on this sheet.')
                    : 'Employee ID was not found.';
                $skipped[] = ['code' => $row['code'], 'reason' => $reason];
                continue;
            }
            if (! $person->isPieceSalary()) {
                $skipped[] = ['code' => $person->employee_code, 'reason' => 'Only piece-based people take an imported net salary.'];
                continue;
            }

            $applied[(int) $person->id] = [
                'id' => (int) $person->id,
                'code' => (string) $person->employee_code,
                'amount' => $row['amount'],
            ];
        }

        $applied = array_values($applied);
        $message = count($applied).' piece '.(count($applied) === 1 ? 'salary' : 'salaries').' filled for '.$start->format('d M Y').' – '.$end->format('d M Y').'.';
        if ($skipped !== []) {
            $message .= ' '.count($skipped).' row'.(count($skipped) === 1 ? '' : 's').' skipped.';
        }

        return response()->json([
            'message' => $message,
            'applied' => $applied,
            'skipped' => $skipped,
            'starts_on' => $start->toDateString(),
            'ends_on' => $end->toDateString(),
        ]);
    }

    public function adjustNet(Request $request, SalarySheet $salarySheet, SalarySheetLine $line): JsonResponse
    {
        $this->authorizeAny('salary.manage');
        $this->guard($request, $salarySheet);
        abort_unless((int) $line->salary_sheet_id === (int) $salarySheet->id, 404);
        if (! $salarySheet->isPending()) {
            return response()->json(['message' => 'This salary request is already decided.'], 422);
        }

        $data = $request->validate([
            'net' => ['required', 'numeric', 'min:0', 'max:99999999.99'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        $breakdown = is_array($line->breakdown) ? $line->breakdown : [];
        $computed = array_key_exists('computed_net', $breakdown)
            ? round((float) $breakdown['computed_net'], 2)
            : round(
                (float) $line->earned
                - (float) $line->deductions
                - (float) $line->advance
                + (float) ($breakdown['overtime_pay'] ?? 0),
                2
            );
        $next = round((float) $data['net'], 2);
        $breakdown['computed_net'] = $computed;
        $breakdown['net_adjustment'] = [
            'from' => $computed,
            'to' => $next,
            'delta' => round($next - $computed, 2),
            'reason' => trim($data['reason']),
            'user_id' => $request->user()->id,
            'at' => now()->timezone('Asia/Kolkata')->toIso8601String(),
        ];
        $line->update([
            'net' => $next,
            'breakdown' => $breakdown,
        ]);

        return response()->json([
            'message' => 'Net pay updated for '.$line->employee?->full_name.'.',
            'line_id' => $line->id,
            'net' => $next,
            'computed_net' => $computed,
            'delta' => $breakdown['net_adjustment']['delta'],
            'reason' => $breakdown['net_adjustment']['reason'],
            'sheet_net' => round((float) $salarySheet->lines()->sum('net'), 2),
        ]);
    }

    /**
     * Change one Check-In or Check-Out of a pending sheet. The day is saved as a manual correction,
     * no punch is removed, and the person's line is counted again from the new times.
     */
    public function editPunch(Request $request, SalarySheet $salarySheet, SalarySheetLine $line, AttendanceSessions $sessions, AttendanceCalculator $calculator): JsonResponse
    {
        $this->authorizeAny('attendance.edit');
        $this->guard($request, $salarySheet);
        abort_unless((int) $line->salary_sheet_id === (int) $salarySheet->id, 404);
        if (! $salarySheet->isPending()) {
            return response()->json(['message' => 'This salary request is already decided.'], 422);
        }

        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$salarySheet->starts_on->toDateString(), 'before_or_equal:'.$salarySheet->ends_on->toDateString()],
            'field' => ['required', 'in:in,out'],
            'time' => ['required', 'regex:/^(0?[1-9]|1[0-2]):[0-5]\d\s?(AM|PM)$/i'],
        ]);
        $employee = $line->employee;
        abort_unless($employee, 404);

        preg_match('/^(\d{1,2}):(\d{2})\s?(AM|PM)$/i', trim($data['time']), $parts);
        $hour = ((int) $parts[1]) % 12 + (strtoupper($parts[3]) === 'PM' ? 12 : 0);
        $time = sprintf('%02d:%02d', $hour, (int) $parts[2]);
        $date = Carbon::parse($data['date'], 'Asia/Kolkata')->startOfDay();

        try {
            DB::transaction(function () use ($sessions, $calculator, $employee, $date, $data, $time): void {
                $list = $sessions->editEdge($employee, $date, $data['field'], $time);
                $clocks = $sessions->dayClocks($list);
                $day = AttendanceDay::query()
                    ->where('employee_id', $employee->id)
                    ->whereDate('work_date', $date->toDateString())
                    ->first() ?? new AttendanceDay(['employee_id' => $employee->id, 'work_date' => $date->toDateString()]);
                // Remember which time was typed. A manual day with no flag already had both typed by hand.
                $inEdited = $day->exists ? $day->inIsManual() : false;
                $outEdited = $day->exists ? $day->outIsManual() : false;
                $day->fill([
                    'punch_in' => $clocks['in'],
                    'punch_out' => $clocks['out'],
                    'source' => 'manual',
                    'in_edited' => $inEdited || $data['field'] === 'in',
                    'out_edited' => $outEdited || $data['field'] === 'out',
                    'status' => $day->status ?: 'absent',
                ])->save();
                $calculator->recalculate($employee, $date);
            });
        } catch (\InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        $line = $this->builder->refreshLine($line->load('employee'));
        $sheet = $salarySheet->fresh(['lines']);
        $dates = [];
        $cursor = $sheet->starts_on->copy();
        while ($cursor->lte($sheet->ends_on)) {
            $dates[] = $cursor->toDateString();
            $cursor->addDay();
        }
        $line->load(['employee.department', 'employee.employeeType']);
        $user = $request->user();
        $html = view('operations.salary-sheets._line', [
            'sheet' => $sheet,
            'line' => $line,
            'dates' => $dates,
            'canAdjustNet' => $user->hasPermission('salary.manage'),
            'canEditAdvance' => $user->hasPermission('salary.manage') || $user->hasPermission('advances.manage'),
            'canEditPunch' => true,
        ])->render();

        return response()->json([
            'message' => ($data['field'] === 'in' ? 'Check-In' : 'Check-Out').' saved. '.$employee->full_name.' is counted again.',
            'line_id' => $line->id,
            'html' => $html,
            'totals' => [
                'earned' => round((float) $sheet->lines->sum('earned'), 2),
                'advance' => round((float) $sheet->lines->sum('advance'), 2),
                'deductions' => round((float) $sheet->lines->sum('deductions'), 2),
                'net' => round((float) $sheet->lines->sum('net'), 2),
            ],
        ]);
    }

    private function decide(Request $request, SalarySheet $sheet, string $status, ?string $reason): JsonResponse|RedirectResponse
    {
        $this->authorizeAny('salary.decide');
        $this->guard($request, $sheet);

        if (! $sheet->isPending()) {
            $message = 'This salary request is already decided.';
            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 422);
            }

            return back()->withErrors(['status' => $message]);
        }

        if ($status === 'approved') {
            $sheet->loadMissing('lines.employee');
            $review = $sheet->lines->filter(fn (SalarySheetLine $line) => (float) $line->net < 0);
            if ($review->isNotEmpty() && ! $request->boolean('review_ok')) {
                $names = $review->map(fn (SalarySheetLine $line) => $line->employee?->full_name ?: 'Employee')->implode(', ');
                $message = 'Advance deduction exceeds payable salary for '.$names.'. Review the recovery amount before approving payroll.';
                if ($request->expectsJson()) {
                    return response()->json(['message' => $message, 'review' => true], 422);
                }

                return back()->withErrors(['status' => $message]);
            }
        }

        DB::transaction(function () use ($sheet, $status, $request, $reason): void {
            $sheet->update([
                'status' => $status,
                'decided_by' => $request->user()->id,
                'decided_at' => now(),
                'decision_note' => $reason,
            ]);
            if ($status === 'approved') {
                $this->builder->settleAdvances($sheet, $request->user()->id);
            } else {
                $this->recoveries->cancelSheet($sheet, $request->user()->id);
            }
        });
        $sheet->load(['author', 'decider']);
        $this->notify($sheet, $status, $request->user()->id);

        $message = $status === 'approved'
            ? 'Salary approved.'
            : 'Salary rejected.';

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'payout_url' => $status === 'approved' ? route('salary-sheets.payout-excel', $sheet) : null,
                'bank_url' => $status === 'approved' ? route('bank.index', ['salary_sheet_id' => $sheet->id]) : null,
                'decision' => view('operations.salary-sheets._decision', [
                    'sheet' => $sheet,
                    'canDecide' => true,
                ])->render(),
            ]);
        }

        return back()->with('status', $message);
    }

    private function notify(SalarySheet $sheet, string $event, ?int $exceptUserId = null): void
    {
        $sheet->loadMissing('author');
        $companyId = (int) $sheet->company_id;
        $scope = app(AccessScope::class);

        $recipients = User::query()
            ->where('is_active', true)
            ->whereHas('roles', fn ($query) => $query->whereIn('slug', ['accounts', 'super-admin', 'hr-admin']))
            ->get()
            ->filter(function (User $user) use ($scope, $companyId, $exceptUserId) {
                if ($exceptUserId && (int) $user->id === $exceptUserId) {
                    return false;
                }

                return $user->isSuperAdmin() || in_array($companyId, $scope->companyIds($user), true);
            });

        if (in_array($event, ['approved', 'rejected'], true) && $sheet->author && (int) $sheet->author->id !== (int) $exceptUserId) {
            $recipients->push($sheet->author);
        }

        $recipients->unique('id')->each(fn (User $user) => $user->notify(new SalarySheetNotice($sheet, $event)));
    }

    private function history(Request $request)
    {
        $query = SalarySheet::query()
            ->where('company_id', $this->companyId())
            ->with('department')
            ->withCount('lines')
            ->withSum('lines', 'net');

        if (PayAccess::selfSalary($request->user())) {
            $ownId = PayAccess::ownEmployeeId($request->user()) ?: 0;
            $query->whereHas('lines', fn ($lines) => $lines->where('employee_id', $ownId))
                ->withCount(['lines as lines_count' => fn ($lines) => $lines->where('employee_id', $ownId)])
                ->withSum(['lines as lines_sum_net' => fn ($lines) => $lines->where('employee_id', $ownId)], 'net');
        }

        if ($search = trim((string) $request->input('q', ''))) {
            $query->where(function ($inner) use ($search) {
                $inner->where('title', 'like', '%'.$search.'%')
                    ->orWhereHas('lines.employee', fn ($people) => $people->search($search));
            });
        }
        $status = (string) $request->input('status', '');
        if (in_array($status, ['pending', 'approved', 'rejected'], true)) {
            $query->where('status', $status);
        }

        return $query->latest('id')->paginate(\App\Support\PageSize::resolve($request, 12))->withQueryString();
    }

    private function guardCompanyExport(Request $request): void
    {
        abort_if(PayAccess::selfSalary($request->user()), 403);
    }

    private function guardOwnLine(Request $request, SalarySheetLine $line): void
    {
        if (! PayAccess::selfSalary($request->user())) {
            return;
        }
        abort_unless((int) $line->employee_id === (int) PayAccess::ownEmployeeId($request->user()), 404);
    }

    /**
     * @return array{0: ?Carbon, 1: ?Carbon}
     */
    private function resolveRange(mixed $starts, mixed $ends): array
    {
        try {
            if (! $starts || ! $ends) {
                return [null, null];
            }
            $start = Carbon::parse((string) $starts)->startOfDay();
            $end = Carbon::parse((string) $ends)->startOfDay();
            if ($end->lt($start) || $end->gt($start->copy()->addDays(30))) {
                return [null, null];
            }

            return [$start, $end];
        } catch (\Throwable) {
            return [null, null];
        }
    }

    /**
     * Resolve selected department IDs (`department_ids[]` including `'all'`, or single `department_id`).
     *
     * @param  \Illuminate\Support\Collection<int, Department>  $visible
     * @return array{ids: list<int>, all: bool, raw: list<string>, departments: \Illuminate\Support\Collection<int, Department>, label: string, single: ?Department}
     */
    private function resolveDepartmentScope(Request $request, \Illuminate\Support\Collection $visible, bool $defaultIfEmpty): array
    {
        if ($visible->isEmpty()) {
            return ['ids' => [], 'all' => false, 'raw' => [], 'departments' => collect(), 'label' => '', 'single' => null];
        }

        $inputs = [];
        if ($request->has('department_ids')) {
            $inputs = array_merge($inputs, (array) $request->input('department_ids', []));
        }
        if ($request->filled('department_id')) {
            $inputs[] = $request->input('department_id');
        }

        $tokens = collect($inputs)
            ->map(fn ($value) => strtolower(trim((string) $value)))
            ->filter(fn (string $value) => $value !== '')
            ->unique()
            ->values();

        if ($tokens->contains('all')) {
            $label = $visible->count() === 1 ? $visible->first()->name : 'All Departments';

            return [
                'ids' => $visible->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
                'all' => true,
                'raw' => ['all'],
                'departments' => $visible,
                'label' => $label,
                'single' => $visible->count() === 1 ? $visible->first() : null,
            ];
        }

        $byId = $visible->keyBy(fn (Department $department) => (string) $department->id);
        $picked = $tokens->map(fn (string $token) => $byId->get($token))->filter()->values();

        if ($picked->isEmpty() && $defaultIfEmpty) {
            $default = $visible->firstWhere('code', 'SEAT') ?? $visible->first();
            $picked = $default ? collect([$default]) : collect();
        }

        if ($picked->isEmpty()) {
            return ['ids' => [], 'all' => false, 'raw' => [], 'departments' => collect(), 'label' => '', 'single' => null];
        }

        $ids = $picked->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        $isAll = $picked->count() === $visible->count() && $visible->count() > 1;
        $label = match (true) {
            $picked->count() === 1 => $picked->first()->name,
            $isAll => 'All Departments',
            $picked->count() <= 3 => $picked->pluck('name')->implode(' + '),
            default => $picked->count().' Departments ('.$picked->take(2)->pluck('name')->implode(', ').'…)',
        };

        return [
            'ids' => $ids,
            'all' => $isAll,
            'raw' => $isAll ? ['all'] : array_map(fn (int $id) => (string) $id, $ids),
            'departments' => $picked,
            'label' => $label,
            'single' => $picked->count() === 1 ? $picked->first() : null,
        ];
    }

    /**
     * @param  list<int>  $departmentIds
     */
    private function peopleFor(Request $request, array $departmentIds, ?Carbon $start = null, ?Carbon $end = null)
    {
        if ($departmentIds === []) {
            return collect();
        }

        $people = $this->activeEmployees()
            ->whereIn('department_id', $departmentIds)
            ->with(['department:id,name', 'currentSalary', 'workHour', 'department.workHour', 'shiftSpans'])
            ->reorder('employees.employee_code')
            ->get([
                'employees.id',
                'employees.company_id',
                'employees.department_id',
                'employees.joining_date',
                'employees.employee_code',
                'employees.first_name',
                'employees.middle_name',
                'employees.last_name',
                'employees.salary_type',
            ]);

        if ($start && $end) {
            $piecePeople = $people->filter(fn ($person) => $person->isPieceSalary())->values();
            $summaries = $this->pay->pieceAttendanceSummaries($piecePeople, $start, $end);
            foreach ($piecePeople as $person) {
                $person->setAttribute('attendance_summary', $summaries[(int) $person->id] ?? [
                    'present' => 0,
                    'absent' => 0.0,
                    'leave' => 0.0,
                    'attended_minutes' => 0,
                ]);
            }
        }

        return $people;
    }

    /**
     * @return array{department: ?Department, departmentLabel: string, departmentValues: list<string>, starts: Carbon, ends: Carbon, dates: list<string>, rows: \Illuminate\Support\Collection<int, array<string, mixed>>}|RedirectResponse
     */
    private function attendancePayload(Request $request): array|RedirectResponse
    {
        $this->authorizeAny('salary.view', 'salary.manage', 'attendance.view');
        abort_if(PayAccess::selfSalary($request->user()), 403);
        $data = $request->validate([
            'starts_on' => ['required', 'date'],
            'ends_on' => ['required', 'date', 'after_or_equal:starts_on'],
            'department_id' => ['nullable'],
            'department_ids' => ['nullable'],
            'employee_ids' => ['required', 'array', 'min:1'],
            'employee_ids.*' => ['integer'],
        ]);

        $start = Carbon::parse($data['starts_on'])->startOfDay();
        $end = Carbon::parse($data['ends_on'])->startOfDay();
        if ($end->gt($start->copy()->addDays(30))) {
            return back()->withErrors(['ends_on' => 'Choose 31 days or fewer.'])->withInput();
        }

        $visibleDepartments = Department::query()->visibleTo($request->user())->where('is_active', true)->orderBy('name')->get(['id', 'company_id', 'name', 'code']);
        $deptScope = $this->resolveDepartmentScope($request, $visibleDepartments, false);
        abort_if($deptScope['ids'] === [], 403);

        $people = $this->activeEmployees()
            ->whereIn('department_id', $deptScope['ids'])
            ->whereIn('id', $data['employee_ids'])
            ->with(['department.workHour', 'employeeType', 'workHour', 'shiftSpans'])
            ->reorder('employees.employee_code')
            ->get([
                'employees.id',
                'employees.company_id',
                'employees.employee_code',
                'employees.first_name',
                'employees.middle_name',
                'employees.last_name',
                'employees.salary_type',
                'employees.department_id',
                'employees.employee_type_id',
                'employees.joining_date',
            ]);

        if ($people->isEmpty()) {
            return back()->withErrors(['employee_ids' => 'Choose at least one person.'])->withInput();
        }

        $dates = [];
        $cursor = $start->copy();
        while ($cursor->lte($end)) {
            $dates[] = $cursor->toDateString();
            $cursor->addDay();
        }

        $rows = $people->map(function ($person) use ($start, $end) {
            $pay = $this->pay->range($person, $start, $end, $person->isPieceSalary());
            $days = $pay['days'];
            $present = collect($days)->filter(fn ($cell) => ($cell['status'] ?? '') === 'P')->count();
            $absent = collect($days)->filter(fn ($cell) => ($cell['status'] ?? '') === 'A')->count();

            return [
                'employee' => $person,
                'days' => $days,
                'attended_minutes' => (int) $pay['attended_minutes'],
                'late_minutes' => (int) $pay['late_minutes'],
                'early_minutes' => (int) $pay['early_minutes'],
                'break_minutes' => (int) $pay['break_minutes'],
                'ot_minutes' => (int) ($pay['overtime_minutes'] ?? 0),
                'present_days' => $present,
                'absent_days' => $absent,
                'paid_leave_days' => (float) $pay['paid_leave_days'],
                'unpaid_leave_days' => (float) $pay['unpaid_leave_days'],
            ];
        });

        return [
            'department' => $deptScope['single'],
            'departmentLabel' => $deptScope['label'],
            'departmentValues' => $deptScope['raw'],
            'starts' => $start,
            'ends' => $end,
            'dates' => $dates,
            'rows' => $rows,
        ];
    }

    /**
     * @param  list<int>  $employeeIds
     * @return \Illuminate\Support\Collection<int, SalarySheet>
     */
    private function overlappingSheets(int $companyId, array $employeeIds, Carbon $start, Carbon $end)
    {
        if ($employeeIds === []) {
            return collect();
        }

        return SalarySheet::query()
            ->where('company_id', $companyId)
            ->whereIn('status', ['pending', 'approved'])
            ->whereDate('starts_on', '<=', $end->toDateString())
            ->whereDate('ends_on', '>=', $start->toDateString())
            ->whereHas('lines', fn ($query) => $query->whereIn('employee_id', $employeeIds))
            ->orderByDesc('id')
            ->get(['id', 'title', 'status', 'starts_on', 'ends_on']);
    }

    public function adjustAdvance(Request $request, SalarySheet $salarySheet, SalarySheetLine $line): JsonResponse
    {
        abort_unless($request->user()->hasPermission('salary.manage') || $request->user()->hasPermission('advances.manage'), 403);
        $this->guard($request, $salarySheet);
        abort_unless((int) $line->salary_sheet_id === (int) $salarySheet->id, 404);
        abort_unless(
            Employee::query()->visibleTo($request->user())->whereKey($line->employee_id)->exists(),
            404,
        );
        if (! $salarySheet->isPending()) {
            return response()->json(['message' => 'This salary request is already decided.'], 422);
        }

        $data = $request->validate([
            'advance_id' => ['required', 'integer'],
            'amount' => ['required', 'numeric', 'min:0', 'max:99999999.99'],
            'reason' => ['nullable', 'string', 'max:500'],
            'confirmed' => ['accepted'],
        ]);
        $advance = Advance::query()->whereKey($data['advance_id'])->where('employee_id', $line->employee_id)->firstOrFail();

        try {
            $recovery = $this->recoveries->change(
                $salarySheet,
                $line,
                $advance,
                (float) $data['amount'],
                $data['reason'] ?? null,
                (int) $request->user()->id,
            );
        } catch (\Illuminate\Validation\ValidationException $exception) {
            return response()->json([
                'message' => collect($exception->errors())->flatten()->first(),
                'errors' => $exception->errors(),
            ], 422);
        }

        $line = $line->fresh(['employee.department', 'employee.employeeType']);
        $sheet = $salarySheet->fresh(['lines']);
        $dates = [];
        $cursor = $sheet->starts_on->copy();
        while ($cursor->lte($sheet->ends_on)) {
            $dates[] = $cursor->toDateString();
            $cursor->addDay();
        }
        $user = $request->user();
        $html = view('operations.salary-sheets._line', [
            'sheet' => $sheet,
            'line' => $line,
            'dates' => $dates,
            'canAdjustNet' => $user->hasPermission('salary.manage'),
            'canEditAdvance' => $user->hasPermission('salary.manage') || $user->hasPermission('advances.manage'),
            'canEditPunch' => $user->hasPermission('attendance.edit'),
        ])->render();

        return response()->json([
            'message' => 'Advance deduction saved for '.$line->employee?->full_name.'.',
            'line_id' => $line->id,
            'html' => $html,
            'recovery' => [
                'amount' => (float) $recovery->amount,
                'remaining' => (float) $recovery->closing_balance,
            ],
            'totals' => [
                'earned' => round((float) $sheet->lines->sum('earned'), 2),
                'advance' => round((float) $sheet->lines->sum('advance'), 2),
                'deductions' => round((float) $sheet->lines->sum('deductions'), 2),
                'net' => round((float) $sheet->lines->sum('net'), 2),
            ],
        ]);
    }

    private function guard(Request $request, SalarySheet $sheet): void
    {
        abort_unless((int) $sheet->company_id === $this->companyId(), 404);
    }
}
