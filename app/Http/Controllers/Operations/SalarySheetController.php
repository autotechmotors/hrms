<?php

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Operations\Concerns\UsesWorkspace;
use App\Models\Department;
use App\Models\SalarySheet;
use App\Models\SalarySheetLine;
use App\Models\User;
use App\Notifications\SalarySheetNotice;
use App\Services\AccessScope;
use App\Services\Operations\AttendanceListExporter;
use App\Services\Operations\PayDayMath;
use App\Services\Operations\SalarySheetBuilder;
use App\Services\Operations\SalarySheetExporter;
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
    ) {}

    public function index(Request $request): View
    {
        $this->authorizeAny('salary.view', 'salary.decide', 'payroll.process');
        $user = $request->user();
        $departments = Department::query()->visibleTo($user)->where('is_active', true)->orderBy('name')->get(['id', 'name', 'code']);
        $selected = (int) $request->input('department_id', 0);
        if ($selected === 0) {
            $selected = (int) $departments->firstWhere('code', 'SEAT')?->id;
        }
        if ($selected === 0) {
            $selected = (int) ($departments->first()->id ?? 0);
        }

        $sheets = $this->history($request);
        $canDecide = $user->hasPermission('salary.decide');
        $canDelete = $user->hasPermission('salary.manage') || $user->hasPermission('payroll.process');
        if ($request->ajax() || $request->boolean('partial')) {
            return view('operations.salary-sheets._history', [
                'sheets' => $sheets,
                'canDecide' => $canDecide,
                'canDelete' => $canDelete,
            ]);
        }

        $people = $selected > 0
            ? $this->peopleFor($request, $selected)
            : collect();

        return view('operations.salary-sheets.index', [
            'departments' => $departments,
            'selected' => $selected,
            'people' => $people,
            'sheets' => $sheets,
            'canGenerate' => $canDelete,
            'canDecide' => $canDecide,
            'canDelete' => $canDelete,
            'starts' => $request->input('starts_on', '2026-11-02'),
            'ends' => $request->input('ends_on', '2026-11-06'),
        ]);
    }

    public function people(Request $request): View
    {
        $this->authorizeAny('salary.view', 'salary.manage', 'payroll.process');
        $departmentId = (int) $request->input('department_id');
        abort_unless($departmentId > 0 && Department::query()->visibleTo($request->user())->whereKey($departmentId)->exists(), 404);

        return view('operations.salary-sheets._people', [
            'people' => $this->peopleFor($request, $departmentId),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeAny('salary.manage', 'payroll.process');
        $data = $request->validate([
            'starts_on' => ['required', 'date'],
            'ends_on' => ['required', 'date', 'after_or_equal:starts_on'],
            'department_id' => ['required', 'integer'],
            'employee_ids' => ['required', 'array', 'min:1'],
            'employee_ids.*' => ['integer'],
        ]);

        $start = Carbon::parse($data['starts_on'])->startOfDay();
        $end = Carbon::parse($data['ends_on'])->startOfDay();
        if ($end->gt($start->copy()->addDays(30))) {
            return back()->withErrors(['ends_on' => 'Choose 31 days or fewer. One sheet covers one month.'])->withInput();
        }

        $department = Department::query()->visibleTo($request->user())->whereKey($data['department_id'])->first();
        abort_unless($department, 403);

        $people = $this->activeEmployees()
            ->where('department_id', $department->id)
            ->whereIn('id', $data['employee_ids'])
            ->with('currentSalary')
            ->get(['employees.id', 'employees.employee_code', 'employees.first_name', 'employees.middle_name', 'employees.last_name', 'employees.salary_type']);

        if ($people->isEmpty()) {
            return back()->withErrors(['employee_ids' => 'Choose at least one person in this department.'])->withInput();
        }

        $hoursPeople = $people->filter(fn ($person) => $person->isHoursSalary())->values();
        $piecePeople = $people->filter(fn ($person) => $person->isPieceSalary())->values();
        $unsetPeople = $people->reject(fn ($person) => $person->isHoursSalary() || $person->isPieceSalary())->values();

        if ($unsetPeople->isNotEmpty()) {
            $names = $unsetPeople->map(fn ($person) => $person->full_name.' ('.$person->employee_code.')')->implode(', ');

            return back()->withErrors(['employee_ids' => $names.' need a salary type on the employee profile.'])->withInput();
        }

        // Piece based: no salary sheet — open the attendance list for those dates.
        if ($hoursPeople->isEmpty()) {
            return redirect()->route('salary-sheets.attendance', [
                'starts_on' => $start->toDateString(),
                'ends_on' => $end->toDateString(),
                'department_id' => $department->id,
                'employee_ids' => $piecePeople->pluck('id')->all(),
            ]);
        }

        $errors = [];
        foreach ($hoursPeople as $person) {
            $amount = (float) ($person->currentSalary?->gross_monthly ?? 0);
            if ($amount <= 0) {
                $errors[] = $person->full_name.' ('.$person->employee_code.') needs a monthly salary amount on Hours & pay before generate.';
            }
        }
        if ($errors !== []) {
            return back()->withErrors(['employee_ids' => implode(' ', $errors)])->withInput();
        }

        $allowed = $hoursPeople->pluck('id')->map(fn ($id) => (int) $id)->all();

        $sheet = $this->builder->make(
            (int) $department->company_id,
            (int) $department->id,
            $allowed,
            $start->toDateString(),
            $end->toDateString(),
            $request->user()->id,
            $department->name,
        );

        $this->notify($sheet, 'requested', $request->user()->id);

        $status = 'Salary request sent. The accountant can approve it, or reject it with a reason.';
        if ($piecePeople->isNotEmpty()) {
            $status .= ' '.$piecePeople->count().' piece-based '.($piecePeople->count() === 1 ? 'person was' : 'people were').' left off the salary sheet — use Attendance list for them.';
        }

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
            $payload['department'],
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
            $payload['department'],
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
        $this->authorizeAny('salary.manage', 'payroll.process');
        $this->guard($request, $salarySheet);

        $title = $salarySheet->title;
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
        $this->authorizeAny('salary.view', 'salary.decide', 'payroll.process');
        $this->guard($request, $salarySheet);

        // Pending sheets re-count day-by-day from live joining/salary/attendance so BJ/NS stay correct.
        if ($salarySheet->isPending()) {
            $salarySheet = $this->builder->refreshSheet($salarySheet);
        } else {
            $salarySheet->load(['lines.employee.department', 'lines.employee.employeeType', 'department', 'company', 'author', 'decider']);
        }

        $user = $request->user();

        return view('operations.salary-sheets.show', [
            'sheet' => $salarySheet,
            'canDecide' => $user->hasPermission('salary.decide'),
            'canAdjustNet' => $user->hasPermission('salary.manage')
                || $user->hasPermission('payroll.process'),
            'canDelete' => $user->hasPermission('salary.manage')
                || $user->hasPermission('payroll.process'),
        ]);
    }

    public function excel(Request $request, SalarySheet $salarySheet)
    {
        $this->authorizeAny('salary.view', 'salary.decide', 'payroll.process');
        $this->guard($request, $salarySheet);

        return $this->exporter->excel($salarySheet);
    }

    public function pdf(Request $request, SalarySheet $salarySheet)
    {
        $this->authorizeAny('salary.view', 'salary.decide', 'payroll.process');
        $this->guard($request, $salarySheet);

        return $this->exporter->pdf($salarySheet);
    }

    public function lineExcel(Request $request, SalarySheet $salarySheet, SalarySheetLine $line)
    {
        $this->authorizeAny('salary.view', 'salary.decide', 'payroll.process');
        $this->guard($request, $salarySheet);
        abort_unless((int) $line->salary_sheet_id === (int) $salarySheet->id, 404);

        return $this->exporter->excelPerson($salarySheet, $line);
    }

    public function linePdf(Request $request, SalarySheet $salarySheet, SalarySheetLine $line)
    {
        $this->authorizeAny('salary.view', 'salary.decide', 'payroll.process');
        $this->guard($request, $salarySheet);
        abort_unless((int) $line->salary_sheet_id === (int) $salarySheet->id, 404);

        return $this->exporter->pdfPerson($salarySheet, $line);
    }

    public function adjustNet(Request $request, SalarySheet $salarySheet, SalarySheetLine $line): JsonResponse
    {
        $this->authorizeAny('salary.manage', 'payroll.process');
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

        DB::transaction(function () use ($sheet, $status, $request, $reason): void {
            $sheet->update([
                'status' => $status,
                'decided_by' => $request->user()->id,
                'decided_at' => now(),
                'decision_note' => $reason,
            ]);
            if ($status === 'approved') {
                $this->builder->settleAdvances($sheet);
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
        if ($search = trim((string) $request->input('q', ''))) {
            $query->where(function ($inner) use ($search) {
                $inner->where('title', 'like', '%'.$search.'%')
                    ->orWhereHas('lines.employee', function ($people) use ($search) {
                        $people->where('employee_code', 'like', '%'.$search.'%')
                            ->orWhere('first_name', 'like', '%'.$search.'%')
                            ->orWhere('last_name', 'like', '%'.$search.'%');
                    });
            });
        }
        $status = (string) $request->input('status', '');
        if (in_array($status, ['pending', 'approved', 'rejected'], true)) {
            $query->where('status', $status);
        }

        return $query->latest('id')->paginate(\App\Support\PageSize::resolve($request, 12))->withQueryString();
    }

    private function peopleFor(Request $request, int $departmentId)
    {
        return $this->activeEmployees()
            ->where('department_id', $departmentId)
            ->with('currentSalary')
            ->reorder('employees.employee_code')
            ->get([
                'employees.id',
                'employees.employee_code',
                'employees.first_name',
                'employees.middle_name',
                'employees.last_name',
                'employees.salary_type',
            ]);
    }

    /**
     * @return array{department: Department, starts: Carbon, ends: Carbon, dates: list<string>, rows: \Illuminate\Support\Collection<int, array<string, mixed>>}|RedirectResponse
     */
    private function attendancePayload(Request $request): array|RedirectResponse
    {
        $this->authorizeAny('salary.view', 'salary.manage', 'payroll.process', 'attendance.view');
        $data = $request->validate([
            'starts_on' => ['required', 'date'],
            'ends_on' => ['required', 'date', 'after_or_equal:starts_on'],
            'department_id' => ['required', 'integer'],
            'employee_ids' => ['required', 'array', 'min:1'],
            'employee_ids.*' => ['integer'],
        ]);

        $start = Carbon::parse($data['starts_on'])->startOfDay();
        $end = Carbon::parse($data['ends_on'])->startOfDay();
        if ($end->gt($start->copy()->addDays(30))) {
            return back()->withErrors(['ends_on' => 'Choose 31 days or fewer.'])->withInput();
        }

        $department = Department::query()->visibleTo($request->user())->whereKey($data['department_id'])->first();
        abort_unless($department, 403);

        $people = $this->activeEmployees()
            ->where('department_id', $department->id)
            ->whereIn('id', $data['employee_ids'])
            ->with(['department', 'employeeType'])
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
            $pay = $this->pay->range($person, $start, $end);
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
            'department' => $department,
            'starts' => $start,
            'ends' => $end,
            'dates' => $dates,
            'rows' => $rows,
        ];
    }

    private function guard(Request $request, SalarySheet $sheet): void
    {
        abort_unless((int) $sheet->company_id === $this->companyId(), 404);
    }
}
