<?php

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Operations\Concerns\UsesWorkspace;
use App\Models\CompanySetting;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeHoliday;
use App\Models\Holiday;
use App\Models\Role;
use App\Services\Operations\AttendanceCalculator;
use App\Services\Operations\HolidayResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class HolidayController extends Controller
{
    use UsesWorkspace;

    public function __construct(
        private readonly AttendanceCalculator $attendance,
        private readonly HolidayResolver $holidays,
    ) {}

    public function index(Request $request): View|RedirectResponse|Response
    {
        $this->authorizeAny('holidays.view');
        $year = (int) $request->input('year', now()->year);
        $month = (int) $request->input('month', now()->month);
        $clampedYear = max(1990, min(2100, $year));
        $clampedMonth = max(1, min(12, $month));
        if ($clampedYear !== $year || ($request->filled('month') && $clampedMonth !== $month)) {
            return redirect()->route('holidays.index', ['year' => $clampedYear, 'month' => $clampedMonth]);
        }

        $data = $this->pageData($request, $clampedYear, $clampedMonth);
        if ($request->boolean('partial') && $request->ajax()) {
            return response(view('operations.holidays._body', $data)->render());
        }

        return view('operations.holidays.index', $data);
    }

    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $this->authorizeAny('holidays.manage');
        $companyId = $this->companyId();
        $data = $request->validate([
            'holiday_date' => ['required', 'date'],
            'name' => ['required', 'string', 'max:120'],
            'kind' => ['required', Rule::in(['public', 'cutoff'])],
            'duration_type' => ['nullable', Rule::in(['full_day', 'half_day'])],
            'shift_kind' => ['nullable', Rule::in(['all', 'day', 'night'])],
            'start_time' => ['nullable', 'regex:/^\d{2}:\d{2}(:\d{2})?$/'],
            'end_time' => ['nullable', 'regex:/^\d{2}:\d{2}(:\d{2})?$/'],
            'department_ids' => ['nullable', 'array'],
            'role_ids' => ['nullable', 'array'],
            'employee_ids' => ['nullable', 'array'],
        ]);

        $durationType = $data['duration_type'] ?? 'full_day';
        $shiftKind = $data['shift_kind'] ?? 'all';
        $deptIds = $this->cleanScopeIds($data['department_ids'] ?? null);
        $roleIds = $this->cleanScopeIds($data['role_ids'] ?? null);
        $empIds = $this->cleanScopeIds($data['employee_ids'] ?? null);

        if ($deptIds !== null) {
            $validDepts = Department::query()->where('company_id', $companyId)->whereIn('id', $deptIds)->count();
            if ($validDepts !== count($deptIds)) {
                throw ValidationException::withMessages(['department_ids' => 'Choose valid departments in this company.']);
            }
        }
        if ($roleIds !== null) {
            $validRoles = Role::query()->whereIn('id', $roleIds)->count();
            if ($validRoles !== count($roleIds)) {
                throw ValidationException::withMessages(['role_ids' => 'Choose valid roles.']);
            }
        }
        if ($empIds !== null) {
            $validEmps = Employee::query()->where('company_id', $companyId)->whereIn('id', $empIds)->count();
            if ($validEmps !== count($empIds)) {
                throw ValidationException::withMessages(['employee_ids' => 'Choose valid employees in this company.']);
            }
        }

        $setting = CompanySetting::query()->firstOrCreate(['company_id' => $companyId]);
        $windows = $setting->holidayShiftWindows();
        $defaultShift = $shiftKind === 'night' ? 'night' : 'day';
        $startTime = $this->normalizeClock($data['start_time'] ?? null);
        $endTime = $this->normalizeClock($data['end_time'] ?? null);

        if ($durationType === 'half_day') {
            $startTime ??= $windows[$defaultShift]['start'];
            $endTime ??= $windows[$defaultShift]['half_end'];
        } elseif ($shiftKind !== 'all') {
            $startTime ??= $windows[$defaultShift]['start'];
            $endTime ??= $windows[$defaultShift]['end'];
        } else {
            $startTime = null;
            $endTime = null;
        }

        $existingOnDate = Holiday::query()
            ->where('company_id', $companyId)
            ->whereDate('holiday_date', $data['holiday_date'])
            ->get();
        $targetSig = $this->scopeSignature($durationType, $shiftKind, $deptIds, $roleIds, $empIds);
        foreach ($existingOnDate as $existing) {
            $existingSig = $this->scopeSignature(
                (string) ($existing->duration_type ?: 'full_day'),
                (string) ($existing->shift_kind ?: 'all'),
                $existing->department_ids,
                $existing->role_ids,
                $existing->employee_ids,
            );
            if ($existingSig === $targetSig) {
                throw ValidationException::withMessages([
                    'holiday_date' => 'This date already has a holiday with the same department, role, employee, duration, and shift scope.',
                ]);
            }
        }

        $holiday = Holiday::query()->create([
            'company_id' => $companyId,
            'holiday_date' => $data['holiday_date'],
            'name' => $data['name'],
            'kind' => $data['kind'],
            'duration_type' => $durationType,
            'shift_kind' => $shiftKind,
            'start_time' => $startTime ? $startTime.':00' : null,
            'end_time' => $endTime ? $endTime.':00' : null,
            'department_ids' => $deptIds,
            'role_ids' => $roleIds,
            'employee_ids' => $empIds,
        ]);

        $date = Carbon::parse($holiday->holiday_date);
        $this->refreshCompany($companyId, $date, $holiday);

        $year = $date->year;
        $isScoped = $deptIds !== null || $roleIds !== null || $empIds !== null || $shiftKind !== 'all';
        $scopeTarget = $isScoped ? 'matching staff' : 'everyone';
        $message = $holiday->kind === 'cutoff'
            ? "Holiday added. Cut applied for {$scopeTarget}."
            : ($holiday->isHalfDay()
                ? "Half-day paid holiday added for {$scopeTarget}."
                : "Holiday added. Paid day for {$scopeTarget}.");

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'year' => $year,
                'month' => $date->month,
            ]);
        }

        return redirect()
            ->route('holidays.index', ['year' => $year, 'month' => $date->month])
            ->with('success', $message);
    }

    public function destroy(Request $request, Holiday $holiday): RedirectResponse|JsonResponse
    {
        $this->authorizeAny('holidays.manage');
        abort_unless((int) $holiday->company_id === $this->companyId(), 404);
        $year = $holiday->holiday_date?->year ?? now()->year;
        $date = Carbon::parse($holiday->holiday_date);
        $companyId = (int) $holiday->company_id;
        $snapshot = clone $holiday;
        $holiday->delete();
        $this->refreshCompany($companyId, $date, $snapshot);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Holiday removed. That day is a working day again.']);
        }

        return redirect()
            ->route('holidays.index', ['year' => $year, 'month' => $date->month])
            ->with('success', 'Holiday removed.');
    }

    public function storeEmployee(Request $request): RedirectResponse|JsonResponse
    {
        $this->authorizeAny('holidays.manage');
        $companyId = $this->companyId();
        $range = $request->filled('starts_on') || $request->filled('ends_on');
        $data = $request->validate([
            'employee_id' => ['required', 'integer'],
            'holiday_date' => [Rule::requiredIf(! $range), 'nullable', 'date'],
            'starts_on' => [Rule::requiredIf($range), 'nullable', 'date'],
            'ends_on' => [Rule::requiredIf($range), 'nullable', 'date', 'after_or_equal:starts_on'],
            'name' => ['required', 'string', 'max:120'],
        ]);

        $employee = Employee::query()
            ->visibleTo($request->user())
            ->where('company_id', $companyId)
            ->whereKey((int) $data['employee_id'])
            ->first();

        if (! $employee) {
            throw ValidationException::withMessages(['employee_id' => 'Choose a person you can see.']);
        }

        $start = Carbon::parse($range ? $data['starts_on'] : $data['holiday_date'])->startOfDay();
        $end = Carbon::parse($range ? $data['ends_on'] : $data['holiday_date'])->startOfDay();
        $span = (int) round($start->diffInDays($end)) + 1;
        if ($span > 366) {
            throw ValidationException::withMessages(['ends_on' => 'Choose 366 days or fewer.']);
        }

        $taken = EmployeeHoliday::query()
            ->where('employee_id', $employee->id)
            ->whereDate('holiday_date', '>=', $start->toDateString())
            ->whereDate('holiday_date', '<=', $end->toDateString())
            ->exists();
        if ($taken) {
            throw ValidationException::withMessages([
                $range ? 'starts_on' : 'holiday_date' => 'This person already has a paid day inside that range.',
            ]);
        }

        $dates = [];
        DB::transaction(function () use ($employee, $start, $end, $data, &$dates) {
            $cursor = $start->copy();
            while ($cursor->lte($end)) {
                EmployeeHoliday::query()->create([
                    'employee_id' => $employee->id,
                    'holiday_date' => $cursor->toDateString(),
                    'name' => $data['name'],
                ]);
                $dates[] = $cursor->copy();
                $cursor->addDay();
            }
        });
        foreach ($dates as $date) {
            $this->attendance->recalculate($employee, $date);
        }

        $message = count($dates) === 1
            ? $employee->full_name.' is paid on that day. Everyone else still works.'
            : $employee->full_name.' is paid for '.count($dates).' days. Everyone else still works.';

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'year' => $start->year,
                'month' => $start->month,
            ]);
        }

        return redirect()
            ->route('holidays.index', ['year' => $start->year, 'month' => $start->month])
            ->with('success', 'Paid day saved for '.$employee->full_name.'.');
    }

    public function destroyEmployee(Request $request, EmployeeHoliday $employeeHoliday): RedirectResponse|JsonResponse
    {
        $this->authorizeAny('holidays.manage');
        $employee = Employee::query()
            ->visibleTo($request->user())
            ->where('company_id', $this->companyId())
            ->whereKey($employeeHoliday->employee_id)
            ->first();
        abort_unless($employee !== null, 404);

        $date = Carbon::parse($employeeHoliday->holiday_date);
        $year = $date->year;
        $employeeHoliday->delete();
        $this->attendance->recalculate($employee, $date);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'That day is a working day again for '.$employee->full_name.'.']);
        }

        return redirect()
            ->route('holidays.index', ['year' => $year, 'month' => $date->month])
            ->with('success', 'Paid day removed.');
    }

    /**
     * @return array<string, mixed>
     */
    private function pageData(Request $request, int $year, int $month): array
    {
        $companyId = $this->companyId();
        $setting = CompanySetting::query()->firstOrCreate(['company_id' => $companyId]);

        $departments = Department::query()
            ->visibleTo($request->user())
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name']);

        $roles = Role::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'slug']);

        $employees = Employee::query()
            ->visibleTo($request->user())
            ->where('company_id', $companyId)
            ->with('user.roles:id')
            ->orderBy('employee_code')
            ->get(['id', 'user_id', 'department_id', 'role_id', 'employee_code', 'first_name', 'last_name']);

        $employeeOptions = $employees->map(function (Employee $emp): array {
            $rIds = [];
            if ($emp->role_id) {
                $rIds[] = (int) $emp->role_id;
            }
            foreach ($emp->user?->roles ?? [] as $role) {
                $rIds[] = (int) $role->id;
            }

            return [
                'id' => (int) $emp->id,
                'code' => (string) $emp->employee_code,
                'name' => (string) $emp->full_name,
                'department_id' => $emp->department_id ? (int) $emp->department_id : null,
                'role_ids' => array_values(array_unique(array_filter($rIds))),
            ];
        })->values()->all();

        $deptMap = Department::query()
            ->where('company_id', $companyId)
            ->pluck('name', 'id')
            ->all();
        $roleMap = Role::query()
            ->pluck('name', 'id')
            ->all();
        $empMap = Employee::query()
            ->where('company_id', $companyId)
            ->get(['id', 'employee_code', 'first_name', 'last_name'])
            ->mapWithKeys(fn (Employee $e) => [(int) $e->id => $e->employee_code.' · '.$e->full_name])
            ->all();

        return [
            'year' => $year,
            'month' => $month,
            'holidays' => Holiday::query()
                ->visibleTo($request->user())
                ->where('company_id', $companyId)
                ->whereYear('holiday_date', $year)
                ->whereMonth('holiday_date', $month)
                ->orderBy('holiday_date')
                ->orderBy('id')
                ->get(),
            'employeeHolidays' => EmployeeHoliday::query()
                ->whereHas('employee', function ($query) use ($request, $companyId) {
                    $query->visibleTo($request->user())->where('company_id', $companyId);
                })
                ->whereYear('holiday_date', $year)
                ->whereMonth('holiday_date', $month)
                ->with('employee')
                ->orderBy('holiday_date')
                ->get(),
            'employees' => $employees,
            'departments' => $departments,
            'roles' => $roles,
            'employeeOptions' => $employeeOptions,
            'deptMap' => $deptMap,
            'roleMap' => $roleMap,
            'empMap' => $empMap,
            'shiftDefaults' => $setting->holidayShiftWindows(),
            'holidayResolver' => $this->holidays,
            'canEdit' => $request->user()->hasPermission('holidays.manage'),
            'kindMeta' => Holiday::KINDS,
            'kindHelp' => Holiday::KIND_HELP,
        ];
    }

    private function refreshCompany(int $companyId, Carbon $date, ?Holiday $holiday = null): void
    {
        $query = Employee::query()
            ->where('company_id', $companyId)
            ->where(function ($query) {
                $query->whereDoesntHave('employmentStatus')
                    ->orWhereHas('employmentStatus', fn ($status) => $status->where('is_exit', false));
            })
            ->with(['workHour', 'department.workHour', 'shiftSpans', 'user.roles']);

        if ($holiday !== null) {
            if (! empty($holiday->employee_ids)) {
                $query->whereIn('id', array_map('intval', $holiday->employee_ids));
            }
            if (! empty($holiday->department_ids)) {
                $query->whereIn('department_id', array_map('intval', $holiday->department_ids));
            }
        }

        $query->orderBy('id')->each(function (Employee $employee) use ($date, $holiday): void {
            if ($holiday !== null && ! $this->holidays->matchesEmployee($employee, $date, $holiday)) {
                return;
            }
            $this->attendance->recalculate($employee, $date);
        });
    }

    /**
     * @param  mixed  $raw
     * @return list<int>|null
     */
    private function cleanScopeIds(mixed $raw): ?array
    {
        if (! is_array($raw)) {
            return null;
        }
        $filtered = array_values(array_filter($raw, fn ($v) => (string) $v !== '' && (string) $v !== 'all'));
        $ids = array_values(array_unique(array_filter(array_map('intval', $filtered), fn (int $v) => $v > 0)));
        sort($ids);

        return $ids === [] ? null : $ids;
    }

    private function normalizeClock(?string $raw): ?string
    {
        $raw = $raw !== null ? trim($raw) : '';
        if ($raw === '' || ! preg_match('/^(\d{2}:\d{2})/', $raw, $match)) {
            return null;
        }

        return $match[1];
    }

    /**
     * @param  list<int>|null  $deptIds
     * @param  list<int>|null  $roleIds
     * @param  list<int>|null  $empIds
     */
    private function scopeSignature(string $duration, string $shift, ?array $deptIds, ?array $roleIds, ?array $empIds): string
    {
        $norm = static function (?array $ids): array {
            if (! is_array($ids)) {
                return [];
            }
            $out = array_values(array_unique(array_map('intval', $ids)));
            sort($out);

            return $out;
        };

        return json_encode([$duration, $shift, $norm($deptIds), $norm($roleIds), $norm($empIds)]) ?: '';
    }
}
