<?php

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Operations\Concerns\UsesWorkspace;
use App\Models\AttendanceDay;
use App\Models\AttendancePunch;
use App\Models\AttendanceSession;
use App\Models\AttendancePunchSkip;
use App\Models\AttendanceRule;
use App\Models\Department;
use App\Models\Device;
use App\Models\Employee;
use App\Models\EmployeeCredential;
use App\Models\GatePass;
use App\Services\Devices\DeviceSync;
use App\Services\Devices\TerminalPunch;
use App\Services\Operations\AttendanceCalculator;
use App\Services\Operations\AttendanceSessions;
use App\Services\Operations\PayDayMath;
use App\Support\Clock;
use App\Support\StoredImage;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class AttendanceController extends Controller
{
    use UsesWorkspace;

    public function index(Request $request): View
    {
        $this->authorizeAny('attendance.view');
        if (! $request->boolean('partial')) {
            $this->pull();
        }
        $date = Carbon::parse($request->input('date', now()->toDateString()))->startOfDay();
        $companyId = $this->companyId();
        $canEdit = $request->user()->hasPermission('attendance.edit');
        $status = trim((string) $request->input('status', ''));

        $filtered = $this->activeEmployees()->with(['department']);
        $this->applyEmployeeFilters($filtered, $request);
        $scopedIds = (clone $filtered)->pluck('id');
        $workDate = $date->toDateString();
        // Auto Calculate: every open date (full load or date switch) fills missing day rows.
        // Full load also heals stuck sessions across recent dates.
        $this->ensureOpenDate($date, $this->activeEmployees()->pluck('id'), ! $request->boolean('partial'));

        $statusRows = AttendanceDay::query()
            ->whereIn('employee_id', $scopedIds)
            ->whereDate('work_date', $workDate)
            ->get(['employee_id', 'status', 'punch_in', 'punch_out']);

        if ($status === 'pending') {
            $filtered->whereNotIn('id', $statusRows->pluck('employee_id')->all());
        } elseif ($status === 'missing_out') {
            $matched = $this->missingOutIds($scopedIds, $workDate, $statusRows);
            $filtered->whereIn('id', $matched ?: [0]);
        } elseif ($status !== '') {
            $matched = $statusRows->where('status', $status)->pluck('employee_id')->all();
            $filtered->whereIn('id', $matched ?: [0]);
        }

        $employees = $filtered->paginate(\App\Support\PageSize::resolve($request, 30))->withQueryString();
        $days = AttendanceDay::query()
            ->whereIn('employee_id', $employees->pluck('id'))
            ->whereDate('work_date', $workDate)
            ->get()
            ->keyBy('employee_id');
        $dateKey = $date->toDateString();
        $punches = $this->dayPunches($employees->pluck('id'), $date);
        $passes = $this->passesFor($employees->pluck('id'), $date);
        $gates = $this->gateCardsFromPasses($passes);
        $sessionsByEmp = app(AttendanceSessions::class)->forBatchRange(
            $employees->getCollection(),
            $date,
            $date,
            $days->map(fn (AttendanceDay $day): Collection => collect([$dateKey => $day])),
        );
        $outs = [];
        $workeds = [];
        foreach ($employees as $employee) {
            $day = $days->get($employee->id);
            $list = $punches->get($employee->id, collect());
            $dayPasses = $passes->get($employee->id, collect());
            $daySessions = ($sessionsByEmp->get((int) $employee->id) ?? collect())->get($dateKey, collect());
            $inAt = $day?->punch_in
                ? Carbon::parse($dateKey.' '.$day->punch_in, 'Asia/Kolkata')
                : $this->doorIn($list)?->punched_at?->copy()->timezone('Asia/Kolkata');
            $resolvedOut = $this->resolvedOutAt($date, $day, $this->doorOut($list), $dayPasses, $list, $daySessions);
            $outs[$employee->id] = [
                'display' => $resolvedOut ? Clock::time($resolvedOut) : '—',
                'input' => $resolvedOut ? Clock::input($resolvedOut) : '',
            ];
            $workeds[$employee->id] = $this->resolvedWorkedMinutes($date, $employee, $day, $daySessions, $dayPasses, $resolvedOut, $inAt, $list);
        }
        $stats = $this->dayStats($scopedIds->count(), $statusRows);
        $partial = $request->ajax() || $request->boolean('partial');

        return view($partial ? 'operations.attendance._list' : 'operations.attendance.index', [
            'date' => $date,
            'employees' => $employees,
            'picker' => $partial ? collect() : $this->assignableEmployees($canEdit)->get(['id', 'employee_code', 'first_name', 'middle_name', 'last_name']),
            'days' => $days,
            'punches' => $punches,
            'gates' => $gates,
            'outs' => $outs,
            'workeds' => $workeds,
            'stats' => $stats,
            'departments' => $partial ? collect() : Department::query()->visibleTo($request->user())->orderBy('name')->get(),
            'filters' => [
                'q' => trim((string) $request->input('q', '')),
                'department_id' => $request->input('department_id'),
                'status' => $status,
            ],
            'rule' => $partial ? null : AttendanceRule::forCompany($companyId),
            'canEdit' => $canEdit,
            'portraits' => $this->portraits($employees->getCollection()),
            'stamp' => $this->attendanceStamp($date, $scopedIds),
        ]);
    }

    public function updateRule(Request $request): RedirectResponse
    {
        $this->authorizeAny('attendance.edit');
        $data = $request->validate([
            'grace_minutes' => ['required', 'integer', 'min:0', 'max:240'],
            'half_day_minutes' => ['nullable', 'integer', 'min:1', 'max:1440'],
            'full_day_minutes' => ['nullable', 'integer', 'min:1', 'max:1440'],
            'mark_absent_without_punch' => ['nullable', 'boolean'],
            'holiday_sandwich_enabled' => ['nullable', 'boolean'],
            'store_selfie' => ['nullable', 'boolean'],
        ]);

        AttendanceRule::query()->updateOrCreate(
            ['company_id' => $this->companyId()],
            [
                'grace_minutes' => $data['grace_minutes'],
                'half_day_minutes' => ! empty($data['half_day_minutes']) ? (int) $data['half_day_minutes'] : null,
                'full_day_minutes' => ! empty($data['full_day_minutes']) ? (int) $data['full_day_minutes'] : null,
                'mark_absent_without_punch' => $request->boolean('mark_absent_without_punch'),
                'holiday_sandwich_enabled' => $request->boolean('holiday_sandwich_enabled'),
                'store_selfie' => $request->boolean('store_selfie'),
            ],
        );

        return back()->with('success', 'Attendance rule saved.');
    }

    public function punch(Request $request, AttendanceCalculator $calculator): RedirectResponse
    {
        $this->authorizeAny('attendance.edit');
        $data = $request->validate([
            'employee_id' => ['required', 'integer'],
            'work_date' => ['required', 'date'],
            'punch_in' => ['nullable', 'date_format:H:i'],
            'punch_out' => ['nullable', 'date_format:H:i'],
            'remarks' => ['nullable', 'string', 'max:255'],
        ]);
        $employee = $this->assignableEmployees(true)->findOrFail($data['employee_id']);
        $day = AttendanceDay::query()
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', $data['work_date'])
            ->first() ?? new AttendanceDay([
                'employee_id' => $employee->id,
                'work_date' => $data['work_date'],
            ]);
        $day->fill([
            'punch_in' => $data['punch_in'] ?: null,
            'punch_out' => $data['punch_out'] ?: null,
            'remarks' => $data['remarks'] ?? null,
            'source' => 'manual',
            'in_edited' => false,
            'out_edited' => false,
            'status' => $day->status ?: 'absent',
        ])->save();
        app(AttendanceSessions::class)->replaceManual($employee, Carbon::parse($data['work_date']), $data['punch_in'] ?: null, $data['punch_out'] ?: null);
        $calculator->recalculate($employee, Carbon::parse($data['work_date']));

        return redirect()->route('attendance.index', array_filter([
            'date' => $data['work_date'],
            'q' => $request->input('q'),
            'department_id' => $request->input('department_id'),
            'status' => $request->input('status'),
        ]))->with('success', 'Punch saved.');
    }

    public function updateDay(Request $request, Employee $employee, AttendanceCalculator $calculator): RedirectResponse|JsonResponse
    {
        $this->authorizeAny('attendance.edit');
        $this->guardEmployee($employee);
        $data = $request->validate([
            'work_date' => ['required', 'date'],
            'punch_in' => ['nullable', 'date_format:H:i'],
            'punch_out' => ['nullable', 'date_format:H:i'],
        ]);
        if (($data['punch_out'] ?? null) && ! ($data['punch_in'] ?? null)) {
            return $this->dayEditFailed($request, __('Add the in time before the out time.'));
        }
        $employee->loadMissing('workHour');
        $night = ($employee->workHour?->shift_kind ?? 'day') === 'night';
        if (($data['punch_in'] ?? null) && ($data['punch_out'] ?? null) && $data['punch_out'] <= $data['punch_in'] && ! $night) {
            return $this->dayEditFailed($request, __('Punch out must be after punch in.'));
        }

        $this->replaceDay($employee, $data['work_date'], $data['punch_in'] ?? null, $data['punch_out'] ?? null, $calculator);

        $message = ($data['punch_in'] ?? null) ? __('Attendance updated.') : __('Attendance for that date deleted.');
        if ($request->ajax() || $request->expectsJson()) {
            return response()->json(['message' => $message]);
        }

        return redirect()
            ->route('attendance.show', ['employee' => $employee, 'date' => $data['work_date']])
            ->with('success', $message);
    }

    private function dayEditFailed(Request $request, string $message): RedirectResponse|JsonResponse
    {
        if ($request->ajax() || $request->expectsJson()) {
            return response()->json(['message' => $message], 422);
        }

        return back()->with('error', $message);
    }

    public function destroyDay(Request $request, Employee $employee, AttendanceCalculator $calculator): RedirectResponse
    {
        $this->authorizeAny('attendance.edit');
        $this->guardEmployee($employee);
        $data = $request->validate([
            'work_date' => ['required', 'date'],
        ]);
        $this->replaceDay($employee, $data['work_date'], null, null, $calculator);

        return redirect()
            ->route('attendance.show', ['employee' => $employee, 'date' => $data['work_date']])
            ->with('success', 'Attendance for that date deleted.');
    }

    public function recalculate(Request $request, AttendanceCalculator $calculator)
    {
        $this->authorizeAny('attendance.recalculate', 'attendance.edit');
        $data = $request->validate(['work_date' => ['required', 'date']]);
        $date = Carbon::parse($data['work_date'])->startOfDay();
        $ids = $this->activeEmployees()->pluck('id');
        app(DeviceSync::class)->healStuckDays($ids, $date, $date);
        $this->ensureOpenDate($date, $ids, false);
        Employee::query()->whereIn('id', $ids)->orderBy('id')->each(
            fn (Employee $employee) => $calculator->recalculate($employee, $date)
        );

        if ($request->ajax() || $request->boolean('partial')) {
            return response()->json([
                'ok' => true,
                'message' => __('Attendance calculated from punches, shifts, leave, and holidays.'),
                'date' => $date->toDateString(),
            ]);
        }

        return redirect()->route('attendance.index', ['date' => $date->toDateString()])->with('success', 'Attendance calculated from punches, shifts, leave, and holidays.');
    }

    public function show(Request $request, Employee $employee): View
    {
        $this->authorizeAny('attendance.view');
        $this->guardEmployee($employee);
        $this->pull();
        $selected = Carbon::parse($request->input('date', now()->toDateString()))->startOfDay();
        $this->ensureOpenDate($selected, collect([$employee->id]), true);
        $this->ensureMonth($employee, $selected->copy()->startOfMonth());
        $employee->load(['department', 'employeeType', 'credentials']);

        return view('operations.attendance.show', [
            'employee' => $employee,
            'month' => $selected->copy()->startOfMonth(),
            'selected' => $selected->toDateString(),
            'payload' => $this->monthPayload($employee, $selected->copy()->startOfMonth()),
            'credentials' => $employee->credentials,
            'canEdit' => $request->user()->hasPermission('attendance.edit'),
            'canTest' => $request->user()->isSuperAdmin(),
        ]);
    }

    public function testPunch(Request $request, Employee $employee, TerminalPunch $punches): JsonResponse
    {
        abort_unless($request->user()->isSuperAdmin(), 403);
        $this->authorizeAny('attendance.view');
        $this->guardEmployee($employee);
        $data = $request->validate([
            'direction' => ['required', 'in:in,out'],
            'open_door' => ['required', 'boolean'],
        ]);

        try {
            $result = $punches->record($employee, $data['direction'], $request->boolean('open_door'));
        } catch (\RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        } catch (\Throwable) {
            return response()->json(['message' => 'The face terminal did not answer.'], 422);
        }

        $side = $result['direction'] === 'out' ? 'OUT' : 'IN';
        if ($result['manual']) {
            $message = 'Punch '.$side.' saved at '.$result['at'].'. This day is Manual, so the register time stayed as it was.';
        } elseif ($result['door_requested'] && $result['door']) {
            $message = 'Punch '.$side.' saved at '.$result['at'].'. The '.$side.' door opened.';
        } elseif ($result['door_requested']) {
            $message = 'Punch '.$side.' saved at '.$result['at'].'. The '.$side.' door did not open.';
        } else {
            $message = 'Punch '.$side.' saved at '.$result['at'].'. The door stayed closed.';
        }

        return response()->json(['message' => $message] + $result);
    }

    public function feed(Request $request): JsonResponse
    {
        $this->authorizeAny('attendance.view');
        $this->pull();
        $date = Carbon::parse($request->input('date', now()->toDateString()))->startOfDay();
        $filtered = $this->activeEmployees();
        $this->applyEmployeeFilters($filtered, $request);
        $ids = (clone $filtered)->pluck('id');
        $stamp = $this->attendanceStamp($date, $ids);
        if ((string) $request->input('since') === $stamp) {
            return response()->json([
                'unchanged' => true,
                'since' => $stamp,
                'refreshed_at' => now()->timezone('Asia/Kolkata')->format('h:i:s A'),
            ]);
        }

        $employees = $filtered->get();
        $dateKey = $date->toDateString();
        $days = AttendanceDay::query()
            ->whereIn('employee_id', $employees->pluck('id'))
            ->whereDate('work_date', $dateKey)
            ->get()
            ->keyBy('employee_id');
        $punches = $this->dayPunches($employees->pluck('id'), $date);
        $passes = $this->passesFor($employees->pluck('id'), $date);
        $gates = $this->gateCardsFromPasses($passes);
        $sessionsByEmp = app(AttendanceSessions::class)->forBatchRange(
            $employees,
            $date,
            $date,
            $days->map(fn (AttendanceDay $day): Collection => collect([$dateKey => $day])),
        );

        $portraits = $this->portraits($employees);
        $rows = [];
        foreach ($employees as $employee) {
            $day = $days->get($employee->id);
            $list = $punches->get($employee->id, collect());
            $dayPasses = $passes->get($employee->id, collect());
            $daySessions = ($sessionsByEmp->get((int) $employee->id) ?? collect())->get($dateKey, collect());
            $cards = $gates->get($employee->id, []);
            $inPunch = $this->doorIn($list);
            $outPunch = $this->doorOut($list);
            $inAt = $day?->punch_in
                ? Carbon::parse($dateKey.' '.$day->punch_in, 'Asia/Kolkata')
                : $inPunch?->punched_at?->copy()->timezone('Asia/Kolkata');
            $resolvedOut = $this->resolvedOutAt($date, $day, $outPunch, $dayPasses, $list, $daySessions);
            $workedMins = $this->resolvedWorkedMinutes($date, $employee, $day, $daySessions, $dayPasses, $resolvedOut, $inAt, $list);
            $status = $this->dayStatus($day);
            $rows[(string) $employee->id] = [
                'photo' => $portraits->get($employee->id),
                'in' => Clock::time($day?->punch_in ?: $inPunch?->punched_at),
                'out' => $resolvedOut ? Clock::time($resolvedOut) : '—',
                'passes' => $cards,
                'in_input' => Clock::input($day?->punch_in ?: $inPunch?->punched_at),
                'out_input' => $resolvedOut ? Clock::input($resolvedOut) : '',
                'worked' => $this->workedLabel($workedMins),
                'status' => $status['label'],
                'status_class' => $status['class'],
                'mark' => $this->entryMark($day),
                'in_photo' => $this->photoUrl($inPunch, 'attendance.punch.photo'),
                'out_photo' => $this->photoUrl($outPunch, 'attendance.punch.photo'),
            ];
        }

        return response()->json([
            'refreshed_at' => now()->timezone('Asia/Kolkata')->format('h:i:s A'),
            'since' => $stamp,
            'rows' => $rows,
        ]);
    }

    public function employeeFeed(Request $request, Employee $employee): JsonResponse
    {
        $this->authorizeAny('attendance.view');
        $this->guardEmployee($employee);
        $this->pull();
        $month = $request->filled('month')
            ? Carbon::parse($request->string('month')->toString().'-01')->startOfMonth()
            : Carbon::parse($request->input('date', now()->toDateString()))->startOfMonth();
        $this->ensureMonth($employee, $month);
        $stamp = $this->monthStamp($employee, $month);
        if ((string) $request->input('since') === $stamp) {
            return response()->json([
                'unchanged' => true,
                'since' => $stamp,
                'refreshed_at' => now()->timezone('Asia/Kolkata')->format('h:i:s A'),
            ]);
        }

        $employee->load('credentials');

        return response()->json($this->monthPayload($employee, $month));
    }

    public function punchPhoto(AttendancePunch $punch): Response
    {
        $this->authorizeAny('attendance.view');
        $punch->loadMissing('employee');
        $this->guardEmployee($punch->employee);

        return $this->imageResponse($punch->image);
    }

    public function credentialPhoto(EmployeeCredential $credential): Response
    {
        $this->authorizeAny('attendance.view');
        $credential->loadMissing('employee');
        $this->guardEmployee($credential->employee);

        return $this->imageResponse($credential->content);
    }

    protected function applyEmployeeFilters(Builder $query, Request $request): void
    {
        $q = trim((string) $request->input('q', ''));
        if ($q !== '') {
            $query->search($q);
        }

        if ($request->filled('department_id')) {
            $query->where('department_id', $request->integer('department_id'));
        }
    }

    /**
     * @param  Collection<int, AttendanceDay>  $days
     * @return array<string, int>
     */
    protected function dayStats(int $totalEmployees, Collection $days): array
    {
        $counts = [
            'present' => 0,
            'late' => 0,
            'half_day' => 0,
            'absent' => 0,
            'on_leave' => 0,
            'holiday' => 0,
            'weekly_off' => 0,
            'unmarked' => 0,
            'pending' => max(0, $totalEmployees - $days->count()),
        ];

        foreach ($days as $day) {
            if (array_key_exists($day->status, $counts)) {
                $counts[$day->status]++;
            }
        }

        $counts['working'] = $counts['present'] + $counts['late'] + $counts['half_day'];

        return $counts;
    }

    /**
     * @param  Collection<int, Employee>  $employees
     * @return Collection<int, string>
     */
    protected function portraits(Collection $employees): Collection
    {
        if ($employees->isEmpty()) {
            return collect();
        }

        $faces = EmployeeCredential::query()
            ->whereIn('employee_id', $employees->pluck('id'))
            ->where('kind', 'face')
            ->whereNotNull('content')
            ->orderBy('slot')
            ->get(['id', 'employee_id', 'slot'])
            ->groupBy('employee_id');

        return $employees->mapWithKeys(function (Employee $employee) use ($faces) {
            $face = $faces->get($employee->id, collect())->first();
            if ($face) {
                return [$employee->id => route('attendance.credential.photo', $face)];
            }
            if (filled($employee->photograph_path)) {
                return [$employee->id => route('employees.photo', $employee)];
            }

            return [$employee->id => null];
        });
    }

    protected function pull(): void
    {
        try {
            app(DeviceSync::class)->pullPunches();
        } catch (\Throwable) {
            // The page still shows punches already stored.
        }
    }

    /**
     * Auto Calculate for one open date. Rebuilds punched / stuck rows, then marks
     * everyone still without a day row (absent, weekly off, holiday, leave).
     * Full register open also heals stuck sessions over the last 90 days.
     *
     * @param  Collection<int, int|string>  $employeeIds
     */
    protected function ensureOpenDate(Carbon $date, Collection $employeeIds, bool $healRecent = false): void
    {
        if ($employeeIds->isEmpty()) {
            return;
        }

        $workDate = $date->toDateString();
        $ids = $employeeIds->map(fn ($id) => (int) $id)->unique()->values();
        $sessionIds = AttendanceSession::query()
            ->whereIn('employee_id', $ids)
            ->whereDate('work_date', $workDate)
            ->pluck('employee_id')
            ->map(fn ($id) => (int) $id)
            ->unique();
        $dayIns = AttendanceDay::query()
            ->whereIn('employee_id', $ids)
            ->whereDate('work_date', $workDate)
            ->whereNotNull('punch_in')
            ->pluck('employee_id')
            ->map(fn ($id) => (int) $id);
        $punched = AttendancePunch::query()
            ->whereIn('employee_id', $ids)
            ->whereBetween('punched_at', [$date->copy()->startOfDay(), $date->copy()->endOfDay()])
            ->distinct()
            ->pluck('employee_id')
            ->map(fn ($id) => (int) $id);
        $hasDay = AttendanceDay::query()
            ->whereIn('employee_id', $ids)
            ->whereDate('work_date', $workDate)
            ->pluck('employee_id')
            ->map(fn ($id) => (int) $id);

        $emptyManual = AttendanceDay::query()
            ->whereIn('employee_id', $ids)
            ->whereDate('work_date', $workDate)
            ->where('source', 'manual')
            ->where(function ($query): void {
                $query->whereNull('punch_in')->orWhere('punch_in', '');
            })
            ->where(function ($query): void {
                $query->whereNull('punch_out')->orWhere('punch_out', '');
            })
            ->where('in_edited', false)
            ->where('out_edited', false)
            ->pluck('employee_id')
            ->map(fn ($id) => (int) $id);

        $earlyPassIds = GatePass::query()
            ->whereIn('employee_id', $ids)
            ->whereDate('date', $workDate)
            ->where('is_early_leave', true)
            ->whereIn('status', [GatePass::STATUS_APPROVED, GatePass::STATUS_EXPIRED])
            ->whereNotNull('out_at')
            ->whereNull('in_at')
            ->pluck('employee_id');

        $earlyOpen = AttendanceSession::query()
            ->whereIn('employee_id', $ids)
            ->whereDate('work_date', $workDate)
            ->whereNull('out_at')
            ->whereIn('employee_id', $earlyPassIds)
            ->pluck('employee_id')
            ->map(fn ($id) => (int) $id);

        $earlyDayOpen = AttendanceDay::query()
            ->whereIn('employee_id', $ids)
            ->whereDate('work_date', $workDate)
            ->whereNotNull('punch_in')
            ->whereNull('punch_out')
            ->whereIn('employee_id', $earlyPassIds)
            ->pluck('employee_id')
            ->map(fn ($id) => (int) $id);

        $todo = $dayIns->merge($punched)->unique()->diff($sessionIds)
            ->merge($punched->diff($hasDay))
            ->merge($emptyManual->intersect($punched))
            ->merge($earlyOpen)
            ->merge($earlyDayOpen)
            ->unique()
            ->values();

        $sync = app(DeviceSync::class);
        if ($todo->isNotEmpty()) {
            Employee::query()->whereIn('id', $todo->all())->get()->each(function (Employee $employee) use ($sync, $date): void {
                try {
                    $sync->rebuildDay($employee, $date);
                } catch (\Throwable) {
                    // The register still shows the punches already stored.
                }
            });
        }

        $hasDay = AttendanceDay::query()
            ->whereIn('employee_id', $ids)
            ->whereDate('work_date', $workDate)
            ->pluck('employee_id')
            ->map(fn ($id) => (int) $id);
        $missing = $ids->diff($hasDay)->values();
        if ($missing->isNotEmpty()) {
            $calculator = app(AttendanceCalculator::class);
            Employee::query()->whereIn('id', $missing->all())->orderBy('id')->each(
                function (Employee $employee) use ($calculator, $date): void {
                    try {
                        $calculator->recalculate($employee, $date);
                    } catch (\Throwable) {
                        // Row stays Not calculated until the next open or Calculate.
                    }
                }
            );
        }

        if ($healRecent) {
            $to = now('Asia/Kolkata')->startOfDay();
            $from = $to->copy()->subDays(90);
            $sync->healStuckDays($ids, $from, $to);
        }
    }

    /**
     * Fill every date of the month for one person, so an absent day is listed and not skipped.
     * A date that already has its row is left alone, so a full month costs one query.
     */
    public function ensureMonth(Employee $employee, Carbon $month): void
    {
        $today = now('Asia/Kolkata')->startOfDay();
        $end = $month->copy()->endOfMonth()->startOfDay()->min($today);
        $start = $month->copy()->startOfMonth();
        if ($employee->joining_date && $employee->joining_date->copy()->startOfDay()->gt($start)) {
            $start = $employee->joining_date->copy()->startOfDay();
        }
        if ($start->gt($end)) {
            return;
        }

        $have = AttendanceDay::query()
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', '>=', $start->toDateString())
            ->whereDate('work_date', '<=', $end->toDateString())
            ->pluck('work_date')
            ->map(fn ($date) => Carbon::parse($date)->toDateString())
            ->flip();
        $ids = collect([$employee->id]);
        for ($cursor = $start->copy(); $cursor->lte($end); $cursor->addDay()) {
            if (! $have->has($cursor->toDateString())) {
                $this->ensureOpenDate($cursor->copy(), $ids, false);
            }
        }
    }

    /**
     * @param  Collection<int, int|string>  $scopedIds
     * @param  Collection<int, AttendanceDay>  $statusRows
     * @return list<int>
     */
    protected function missingOutIds(Collection $scopedIds, string $workDate, Collection $statusRows): array
    {
        $fromDays = $statusRows
            ->filter(fn (AttendanceDay $day) => $day->punch_in && ! $day->punch_out)
            ->pluck('employee_id')
            ->map(fn ($id) => (int) $id);
        $fromSessions = AttendanceSession::query()
            ->whereIn('employee_id', $scopedIds)
            ->whereDate('work_date', $workDate)
            ->whereNull('out_at')
            ->pluck('employee_id')
            ->map(fn ($id) => (int) $id);

        return $fromDays->merge($fromSessions)->unique()->values()->all();
    }

    protected function guardEmployee(?Employee $employee): void
    {
        abort_unless($employee && (int) $employee->company_id === $this->companyId(), 404);
        abort_unless(
            Employee::query()->visibleTo(request()->user())->whereKey($employee->id)->exists(),
            404
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function monthPayload(Employee $employee, Carbon $month): array
    {
        $start = $month->copy()->startOfMonth();
        $end = $month->copy()->endOfMonth();
        $face = $employee->credentials->first(fn (EmployeeCredential $item) => $item->kind === 'face' && StoredImage::mimeOf($item->content));
        $faceUrl = $face ? route('attendance.credential.photo', $face) : null;
        $punches = AttendancePunch::query()
            ->with('device:id,punch_role')
            ->select(['id', 'employee_id', 'device_id', 'gate_pass_id', 'punched_at', 'direction'])
            ->selectRaw('(CASE WHEN image IS NOT NULL THEN 1 ELSE 0 END) as has_image')
            ->where('employee_id', $employee->id)
            ->whereBetween('punched_at', [$start->copy()->startOfDay(), $end->copy()->endOfDay()])
            ->orderBy('punched_at')
            ->orderBy('id')
            ->get()
            ->groupBy(fn (AttendancePunch $punch) => $punch->punched_at->timezone('Asia/Kolkata')->toDateString());
        $storedDays = AttendanceDay::query()
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', '>=', $start->toDateString())
            ->whereDate('work_date', '<=', $end->toDateString())
            ->get()
            ->keyBy(fn (AttendanceDay $day) => $day->work_date->toDateString());
        $passes = GatePass::query()
            ->where('employee_id', $employee->id)
            ->whereIn('status', [GatePass::STATUS_APPROVED, GatePass::STATUS_EXPIRED])
            ->whereDate('date', '>=', $start->toDateString())
            ->whereDate('date', '<=', $end->toDateString())
            ->orderBy('id')
            ->get()
            ->groupBy(fn (GatePass $pass) => $pass->date->toDateString());
        $flatPasses = $passes->flatten();
        $sessionsByDay = app(AttendanceSessions::class)->forRange($employee, $start, $end, $storedDays);
        $shots = $flatPasses->isEmpty()
            ? collect()
            : AttendancePunch::query()
                ->select(['id', 'gate_pass_id', 'direction', 'punched_at'])
                ->selectRaw('(CASE WHEN image IS NOT NULL THEN 1 ELSE 0 END) as has_image')
                ->whereIn('gate_pass_id', $flatPasses->pluck('id'))
                ->orderBy('punched_at')
                ->get()
                ->groupBy('gate_pass_id');

        // Every date of the month is listed, from the joining date up to today, even when the person was absent.
        $today = now('Asia/Kolkata')->toDateString();
        $calendar = collect();
        for ($cursor = $start->copy(); $cursor->lte($end) && $cursor->toDateString() <= $today; $cursor->addDay()) {
            if (! $employee->joining_date || $cursor->toDateString() >= $employee->joining_date->toDateString()) {
                $calendar->push($cursor->toDateString());
            }
        }
        $days = $punches->keys()->merge($storedDays->keys())->merge($passes->keys())->merge($calendar)->unique()->sortDesc()->values()->map(function (string $date) use ($employee, $punches, $storedDays, $passes, $shots, $faceUrl, $sessionsByDay) {
            $list = app(DeviceSync::class)->collapse($punches->get($date, collect())->values());
            $dayPasses = $passes->get($date, collect());
            $day = $storedDays->get($date);
            // In comes only from an IN scan. An OUT-only day must not show the OUT time as In.
            $inPunch = $this->doorIn($list);
            $outPunch = $this->doorOut($list);
            $status = $this->dayStatus($day);
            $entry = $this->shotFor($inPunch, $faceUrl);
            $sessions = $sessionsByDay->get($date, collect());
            $overtime = app(PayDayMath::class)->overtimeLabel($employee, Carbon::parse($date), $day, $dayPasses, $sessions);
            $extra = $overtime ? app(PayDayMath::class)->overtimeOn($employee, Carbon::parse($date), $day, $dayPasses, $sessions)['sessions'] : [];
            $workDay = Carbon::parse($date, 'Asia/Kolkata');
            $inAt = $day?->punch_in
                ? Carbon::parse($date.' '.$day->punch_in, 'Asia/Kolkata')
                : $inPunch?->punched_at?->copy()->timezone('Asia/Kolkata');
            $resolvedOut = $this->resolvedOutAt($workDay, $day, $outPunch, $dayPasses, $list, $sessions);
            $shiftOut = $resolvedOut ? Clock::time($resolvedOut) : null;
            $workedMins = $this->resolvedWorkedMinutes($workDay, $employee, $day, $sessions, $dayPasses, $resolvedOut, $inAt, $list);

            return [
                'date' => $date,
                'label' => Carbon::parse($date)->format('D, d M'),
                'in' => $day?->punch_in ? Clock::time($day->punch_in) : ($inPunch ? Clock::time($inPunch->punched_at) : null),
                'out' => $shiftOut,
                'passes' => $this->gateCardList($dayPasses, $shots),
                'overtime' => $overtime,
                'sessions' => $this->sessionRows($sessions, $extra),
                'timeline' => $this->timelineRows($sessions, $dayPasses, $extra),
                'session_count' => $sessions->count(),
                'worked' => $workedMins !== null ? $this->workedLabel($workedMins) : null,
                'status' => $status['label'],
                'status_class' => $status['class'],
                'mark' => $this->entryMark($day),
                'in_photo' => $entry['photo'],
                'in_note' => $entry['note'],
                'in_input' => Clock::input($day?->punch_in ?: $inPunch?->punched_at),
                'out_input' => $resolvedOut ? Clock::input($resolvedOut) : '',
                'punches' => $list->map(fn (AttendancePunch $punch) => [
                    'time' => Clock::time($punch->punched_at),
                    'direction' => $this->punchLabel($punch, $dayPasses),
                ])->values()->all(),
            ];
        })->values()->all();

        return [
            'refreshed_at' => now()->timezone('Asia/Kolkata')->format('h:i:s A'),
            'since' => $this->monthStamp($employee, $start),
            'face' => $faceUrl,
            'days' => $days,
        ];
    }

    /**
     * @param  Collection<int, array{in: Carbon, out: ?Carbon, minutes: int}>  $sessions
     * @param  list<array{index: int, minutes: int}>  $extra
     * @return list<array<string, mixed>>
     */
    protected function sessionRows(Collection $sessions, array $extra): array
    {
        $extraBy = collect($extra)->keyBy('index');

        return $sessions->values()->map(function (array $session, int $index) use ($extraBy): array {
            $out = $session['out'];
            $nextDay = $out && $out->toDateString() !== $session['in']->toDateString();

            return [
                'n' => $index + 1,
                'in' => Clock::time($session['in']),
                'out' => $out ? Clock::time($out).($nextDay ? ' · '.$out->format('d M') : '') : null,
                'minutes' => (int) $session['minutes'],
                'duration' => $out ? $this->workedLabel($session['minutes']) : null,
                'open' => $out === null,
                'extra' => $extraBy->has($index) ? $this->workedLabel($extraBy->get($index)['minutes']) : null,
            ];
        })->all();
    }

    /**
     * Sessions and gate pass outings in time order, so one list tells the whole day.
     *
     * @param  Collection<int, array{in: Carbon, out: ?Carbon, minutes: int}>  $sessions
     * @param  Collection<int, GatePass>  $passes
     * @param  list<array{index: int, minutes: int}>  $extra
     * @return list<array<string, mixed>>
     */
    protected function timelineRows(Collection $sessions, Collection $passes, array $extra): array
    {
        $rows = collect($this->sessionRows($sessions, $extra))->map(fn (array $row, int $index) => [
            'kind' => 'session',
            'at' => $sessions->values()[$index]['in']->getTimestamp(),
            'label' => 'Session '.$row['n'],
            'from' => $row['in'],
            'to' => $row['out'] ?? 'still in',
            'time' => $row['duration'] ?? 'pending',
            'note' => $row['extra'] ? 'Overtime '.$row['extra'] : '',
        ]);

        $gates = $passes
            ->filter(fn (GatePass $pass) => in_array($pass->status, [GatePass::STATUS_APPROVED, GatePass::STATUS_EXPIRED], true) && $pass->out_at !== null)
            ->map(function (GatePass $pass): array {
                $minutes = $pass->outingMinutes();
                $isEarlyPending = $pass->isEarlyLeave() && $pass->in_at === null;

                return [
                    'kind' => 'gate',
                    'at' => $pass->out_at->getTimestamp(),
                    'label' => 'Gate pass · '.($pass->isOfficeWork() ? 'Factory' : 'Personal'),
                    'from' => Clock::time($pass->out_at),
                    'to' => $pass->in_at ? Clock::time($pass->in_at) : ($isEarlyPending ? 'Early leave' : 'still out'),
                    'time' => $pass->in_at ? $this->workedLabel($minutes) : ($isEarlyPending ? 'Last out' : 'pending'),
                    'note' => $pass->cutoff_label,
                ];
            });

        return $rows->concat($gates)->sortBy('at')->map(fn (array $row) => collect($row)->except('at')->all())->values()->all();
    }
    /**
     * @return array{photo: ?string, note: ?string}
     */
    protected function replaceDay(Employee $employee, string $date, ?string $in, ?string $out, AttendanceCalculator $calculator): void
    {
        $dayStart = Carbon::parse($date, 'Asia/Kolkata')->startOfDay();
        $existing = AttendancePunch::query()
            ->where('employee_id', $employee->id)
            ->whereBetween('punched_at', [$dayStart->copy(), $dayStart->copy()->endOfDay()])
            ->get();
        foreach ($existing as $punch) {
            if ($punch->external_key) {
                AttendancePunchSkip::query()->firstOrCreate(['external_key' => $punch->external_key]);
            }
        }
        if ($existing->isNotEmpty()) {
            AttendancePunch::query()
                ->whereIn('id', $existing->pluck('id'))
                ->delete();
        }

        $inAt = $in ? Carbon::parse($date.' '.$in, 'Asia/Kolkata') : null;
        $outAt = $out ? Carbon::parse($date.' '.$out, 'Asia/Kolkata') : null;
        foreach (['in' => $inAt, 'out' => $outAt] as $direction => $at) {
            if (! $at) {
                continue;
            }
            AttendancePunch::query()->create([
                'employee_id' => $employee->id,
                'punched_at' => $at,
                'direction' => $direction,
                'external_key' => 'manual|'.$employee->id.'|'.$date.'|'.$direction,
            ]);
        }

        $stored = AttendanceDay::query()
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', $date)
            ->first();
        if (! $inAt && ! $outAt) {
            $stored?->delete();
            app(AttendanceSessions::class)->clear($employee, $dayStart);

            return;
        }

        $stored = $stored ?? new AttendanceDay([
            'employee_id' => $employee->id,
            'work_date' => $date,
        ]);
        $stored->fill([
            'punch_in' => $inAt?->format('H:i:s'),
            'punch_out' => $outAt?->format('H:i:s'),
            'source' => 'manual',
            'in_edited' => false,
            'out_edited' => false,
            'status' => $stored->status ?: 'absent',
        ])->save();
        app(AttendanceSessions::class)->replaceManual($employee, $dayStart, $in, $out);
        $calculator->recalculate($employee, $dayStart);
    }

    protected function shotFor(?AttendancePunch $punch, ?string $faceUrl): array
    {
        if (! $punch) {
            return ['photo' => null, 'note' => null];
        }

        $photo = $this->photoUrl($punch, 'attendance.punch.photo');
        if ($photo) {
            return ['photo' => $photo, 'note' => 'Door photo'];
        }

        if ($faceUrl) {
            return ['photo' => $faceUrl, 'note' => 'Enrolled face'];
        }

        return ['photo' => null, 'note' => null];
    }

    protected function photoUrl(?AttendancePunch $punch, string $name): ?string
    {
        if (! $punch) {
            return null;
        }
        if ((int) ($punch->has_image ?? 0) === 1 || StoredImage::mimeOf($punch->image) !== null) {
            return route($name, $punch);
        }

        return null;
    }

    /**
     * @param  Collection<int, int>  $employeeIds
     * @return Collection<int|string, Collection<int, AttendancePunch>>
     */
    protected function dayPunches(Collection $employeeIds, Carbon $date): Collection
    {
        if ($employeeIds->isEmpty()) {
            return collect();
        }

        return AttendancePunch::query()
            ->with('device:id,punch_role')
            ->select(['id', 'employee_id', 'device_id', 'punched_at', 'direction'])
            ->selectRaw('(CASE WHEN image IS NOT NULL THEN 1 ELSE 0 END) as has_image')
            ->whereIn('employee_id', $employeeIds)
            ->whereBetween('punched_at', [$date->copy()->startOfDay(), $date->copy()->endOfDay()])
            ->orderBy('punched_at')
            ->orderBy('id')
            ->get()
            ->groupBy('employee_id');
    }

    /**
     * In photo and In fallback come from an entry scan, never from the OUT door.
     *
     * @param  Collection<int, AttendancePunch>  $punches
     */
    protected function doorIn(Collection $punches): ?AttendancePunch
    {
        return $punches->first(function (AttendancePunch $punch): bool {
            if ($punch->device?->punch_role === Device::ROLE_OUT) {
                return false;
            }

            return $punch->direction === 'in';
        });
    }

    /**
     * Out photo comes from the OUT door. An IN door scan is never the Out.
     *
     * @param  Collection<int, AttendancePunch>  $punches
     */
    protected function doorOut(Collection $punches): ?AttendancePunch
    {
        return $punches->last(function (AttendancePunch $punch): bool {
            if ($punch->device?->punch_role === Device::ROLE_IN) {
                return false;
            }

            return $punch->device?->punch_role === Device::ROLE_OUT || $punch->direction === 'out';
        });
    }

    protected function imageResponse(?string $stored): Response
    {
        $mime = StoredImage::mimeOf($stored);
        $bytes = StoredImage::bytes($stored);
        abort_unless($mime && $bytes, 404);

        return response($bytes, 200, [
            'Content-Type' => $mime,
            'Cache-Control' => 'private, max-age=300',
        ]);
    }

    /**
     * @return array{label: string, class: string}
     */
    protected function entryMark(?AttendanceDay $day): string
    {
        if (! $day || ($day->punch_in === null && $day->punch_out === null)) {
            return '';
        }

        return $day->source === 'manual' ? 'M' : 'A';
    }

    protected function dayStatus(?AttendanceDay $day): array
    {
        $status = $day?->status;
        if ($day?->punch_in && ($status === null || $status === 'absent' || $status === 'pending')) {
            $status = 'present';
        }

        return $this->statusMeta($status);
    }

    /**
     * @param  Collection<int, int>  $employeeIds
     */
    protected function attendanceStamp(Carbon $date, Collection $employeeIds): string
    {
        if ($employeeIds->isEmpty()) {
            return md5($date->toDateString());
        }

        $day = AttendanceDay::query()
            ->whereIn('employee_id', $employeeIds)
            ->whereDate('work_date', $date->toDateString())
            ->max('updated_at');
        $punch = AttendancePunch::query()
            ->whereIn('employee_id', $employeeIds)
            ->whereBetween('punched_at', [$date->copy()->startOfDay(), $date->copy()->endOfDay()])
            ->max('updated_at');

        return md5($date->toDateString().'|'.$day.'|'.$punch.'|'.$employeeIds->count());
    }

    protected function monthStamp(Employee $employee, Carbon $month): string
    {
        $start = $month->copy()->startOfMonth();
        $end = $month->copy()->endOfMonth();
        $day = AttendanceDay::query()
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', '>=', $start->toDateString())
            ->whereDate('work_date', '<=', $end->toDateString())
            ->max('updated_at');
        $punch = AttendancePunch::query()
            ->where('employee_id', $employee->id)
            ->whereBetween('punched_at', [$start->copy()->startOfDay(), $end->copy()->endOfDay()])
            ->max('updated_at');
        $pass = GatePass::query()
            ->where('employee_id', $employee->id)
            ->whereDate('date', '>=', $start->toDateString())
            ->whereDate('date', '<=', $end->toDateString())
            ->max('updated_at');

        return md5($employee->id.'|'.$start->toDateString().'|'.$day.'|'.$punch.'|'.$pass);
    }

    /**
     * @param  Collection<int, GatePass>  $passes
     */
    protected function punchLabel(AttendancePunch $punch, Collection $passes): string
    {
        $pass = $punch->gate_pass_id ? $passes->firstWhere('id', (int) $punch->gate_pass_id) : null;
        if (! $pass instanceof GatePass) {
            return $punch->direction === 'out' ? 'Out' : 'In';
        }

        $kind = $pass->isOfficeWork() ? 'Company' : 'Personal';

        return $kind.' '.($punch->direction === 'out' ? 'out' : 'in');
    }

    /**
     * Load approved/expired gate passes for a group of employees on one date, keyed by employee_id.
     *
     * @param  Collection<int, int|string>  $employeeIds
     * @return Collection<int|string, Collection<int, GatePass>>
     */
    protected function passesFor(Collection $employeeIds, Carbon $date): Collection
    {
        if ($employeeIds->isEmpty()) {
            return collect();
        }

        return GatePass::query()
            ->whereIn('employee_id', $employeeIds)
            ->where('date', $date->toDateString())
            ->whereIn('status', [GatePass::STATUS_APPROVED, GatePass::STATUS_EXPIRED])
            ->orderBy('out_at')
            ->get()
            ->groupBy('employee_id');
    }

    /**
     * @param  Collection<int, int|string>  $employeeIds
     * @return Collection<int|string, list<array<string, mixed>>>
     */
    protected function gateCardsFor(Collection $employeeIds, Carbon $date): Collection
    {
        return $this->gateCardsFromPasses($this->passesFor($employeeIds, $date));
    }

    /**
     * Build formatted gate-pass card payloads from preloaded passes grouped by employee_id.
     *
     * @param  Collection<int|string, Collection<int, GatePass>>  $passesByEmployee
     * @return Collection<int|string, list<array<string, mixed>>>
     */
    protected function gateCardsFromPasses(Collection $passesByEmployee): Collection
    {
        $passes = $passesByEmployee->flatten();
        if ($passes->isEmpty()) {
            return collect();
        }

        $shots = AttendancePunch::query()
            ->select(['id', 'gate_pass_id', 'direction', 'punched_at'])
            ->selectRaw('(CASE WHEN image IS NOT NULL THEN 1 ELSE 0 END) as has_image')
            ->whereIn('gate_pass_id', $passes->pluck('id'))
            ->orderBy('punched_at')
            ->get()
            ->groupBy('gate_pass_id');

        return $passesByEmployee->map(function (Collection $rows) use ($shots): array {
            return $this->gateCardList($rows, $shots);
        });
    }

    /**
     * @param  Collection<int, GatePass>  $passes
     * @param  Collection<int|string, Collection<int, AttendancePunch>>  $shots
     * @return list<array<string, mixed>>
     */
    protected function gateCardList(Collection $passes, Collection $shots): array
    {
        return $passes
            ->filter(fn (GatePass $pass) => in_array($pass->status, [GatePass::STATUS_APPROVED, GatePass::STATUS_EXPIRED], true))
            ->sortBy(fn (GatePass $pass) => $pass->out_at?->getTimestamp() ?? 0)
            ->map(function (GatePass $pass) use ($shots): array {
                $linked = $shots->get($pass->id, collect());
                $outPunch = $linked->first(fn (AttendancePunch $punch) => $punch->direction === 'out') ?? $linked->first();
                $inPunch = $linked->first(fn (AttendancePunch $punch) => $punch->direction === 'in' && $punch->id !== $outPunch?->id);

                return [
                    'taken' => $pass->created_at?->timezone('Asia/Kolkata')->format('d M Y h:i A') ?: '—',
                    'reason' => (string) $pass->reason,
                    'type' => $pass->isOfficeWork() ? 'Factory' : 'Personal',
                    'leave' => $pass->isEarlyLeave() ? 'Early leave' : 'Return',
                    'early' => $pass->isEarlyLeave(),
                    'out' => $pass->out_at ? Clock::time($pass->out_at) : '—',
                    'in' => $pass->in_at ? Clock::time($pass->in_at) : '—',
                    'out_minute' => $pass->out_at ? $pass->out_at->copy()->timezone('Asia/Kolkata')->format('H:i') : '',
                    'out_photo' => $this->photoUrl($outPunch, 'attendance.punch.photo'),
                    'in_photo' => $this->photoUrl($inPunch, 'attendance.punch.photo'),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Resolve display and edit-input OUT times for every employee on the attendance register page.
     *
     * @param  iterable<int, Employee>  $employees
     * @param  Collection<int|string, AttendanceDay>  $days
     * @param  Collection<int|string, Collection<int, AttendancePunch>>  $punches
     * @param  Collection<int|string, Collection<int, GatePass>>  $passes
     * @return array<int, array{display: string, input: string}>
     */
    protected function resolvedOuts(Carbon $date, iterable $employees, Collection $days, Collection $punches, Collection $passes): array
    {
        $outs = [];
        foreach ($employees as $employee) {
            $day = $days->get($employee->id);
            $list = $punches->get($employee->id, collect());
            $resolved = $this->resolvedOutAt($date, $day, $this->doorOut($list), $passes->get($employee->id, collect()), $list);
            $outs[$employee->id] = [
                'display' => $resolved ? Clock::time($resolved) : '—',
                'input' => $resolved ? Clock::input($resolved) : '',
            ];
        }

        return $outs;
    }

    /**
     * Resolve the authoritative last OUT clock for a date:
     * - Manual HR edits always win.
     * - Approved/expired Early Leave gate pass (`is_early_leave = true`, no return punch) always counts as Last OUT.
     * - Closed session ends and later OUT punches override stale day rows, hiding only active unexpired return passes.
     *
     * @param  Collection<int, GatePass>  $dayPasses
     * @param  Collection<int, AttendancePunch>|null  $punches
     * @param  Collection<int, array{in: Carbon, out: ?Carbon, minutes: int}>|null  $sessions
     */
    protected function resolvedOutAt(
        Carbon $date,
        ?AttendanceDay $day,
        ?AttendancePunch $outPunch,
        Collection $dayPasses,
        ?Collection $punches = null,
        ?Collection $sessions = null,
    ): ?Carbon {
        $dateKey = $date->toDateString();
        $inAt = ($day?->punch_in !== null && $day->punch_in !== '')
            ? Carbon::parse($dateKey.' '.$day->punch_in, 'Asia/Kolkata')
            : null;

        $dayOut = null;
        if ($day?->punch_out !== null && $day->punch_out !== '') {
            $dayOut = Carbon::parse($dateKey.' '.$day->punch_out, 'Asia/Kolkata');
            if ($inAt && $dayOut->lessThanOrEqualTo($inAt)) {
                $dayOut->addDay();
            }
        }

        if ($day?->source === 'manual') {
            return $dayOut;
        }

        $sessOut = null;
        if ($sessions !== null) {
            $closed = $sessions->filter(fn (array $s) => ($s['out'] ?? null) !== null)->last();
            if ($closed && $closed['out'] instanceof Carbon) {
                $sessOut = $closed['out']->copy()->timezone('Asia/Kolkata');
            }
        }

        $earlyOut = null;
        $earlyPass = $dayPasses
            ->filter(fn (GatePass $pass) => $pass->isEarlyLeave()
                && in_array($pass->status, [GatePass::STATUS_APPROVED, GatePass::STATUS_EXPIRED], true)
                && $pass->out_at !== null
                && $pass->in_at === null)
            ->sortByDesc('out_at')
            ->first();
        if ($earlyPass?->out_at) {
            $earlyOut = $earlyPass->out_at->copy()->timezone('Asia/Kolkata');
            if ($inAt && $earlyOut->lessThanOrEqualTo($inAt)) {
                $earlyOut = null;
            }
        }

        $punchOut = $outPunch?->punched_at?->copy()->timezone('Asia/Kolkata');
        if ($punchOut !== null && $inAt !== null && $punchOut->lessThanOrEqualTo($inAt)) {
            $punchOut = null;
        }

        if ($punchOut !== null && $dayOut === null && $punches !== null) {
            $returnedAfterOut = $punches->contains(function (AttendancePunch $punch) use ($punchOut): bool {
                $at = $punch->punched_at?->copy()->timezone('Asia/Kolkata');
                if (! $at || $at->lessThanOrEqualTo($punchOut)) {
                    return false;
                }

                return $punch->device?->punch_role !== Device::ROLE_OUT && $punch->direction === 'in';
            });
            if ($returnedAfterOut) {
                $punchOut = null;
            }
        }

        // If an Early Leave pass ended the shift and the employee never clocked back IN after leaving, keep it as Last OUT.
        if ($earlyOut !== null && $punches !== null) {
            $returnedAfterEarly = $punches->contains(function (AttendancePunch $punch) use ($earlyOut): bool {
                $at = $punch->punched_at?->copy()->timezone('Asia/Kolkata');
                if (! $at || $at->lessThanOrEqualTo($earlyOut)) {
                    return false;
                }

                return $punch->device?->punch_role !== Device::ROLE_OUT && $punch->direction === 'in';
            });
            if (! $returnedAfterEarly) {
                $candidate = $dayOut !== null && $dayOut->greaterThan($earlyOut) ? $dayOut : $earlyOut;

                return $candidate;
            }
        } elseif ($earlyOut !== null && $dayOut === null && $punchOut === null) {
            return $sessOut !== null && $sessOut->greaterThan($earlyOut) ? $sessOut : $earlyOut;
        }

        $candidates = array_values(array_filter([$dayOut, $punchOut, $sessOut, $earlyOut]));
        $candidate = null;
        foreach ($candidates as $item) {
            if ($candidate === null || $item->greaterThan($candidate)) {
                $candidate = $item;
            }
        }

        if ($candidate !== null && $this->matchesSuppressedReturnOut($candidate, $dayPasses)) {
            return null;
        }

        return $candidate;
    }

    /**
     * Compute the authoritative total worked minutes displayed on Attendance list, live feed, and employee view
     * so Sessions total, Early Leave passes, and Personal/Office gate passes never mismatch.
     *
     * @param  Collection<int, array{in: Carbon, out: ?Carbon, minutes: int}>  $sessions
     * @param  Collection<int, GatePass>  $dayPasses
     * @param  Collection<int, AttendancePunch>|null  $punches
     */
    protected function resolvedWorkedMinutes(
        Carbon $date,
        Employee $employee,
        ?AttendanceDay $day,
        Collection $sessions,
        Collection $dayPasses,
        ?Carbon $resolvedOut,
        ?Carbon $inAt,
        ?Collection $punches = null,
    ): ?int {
        $openOfficeStillOut = $dayPasses->contains(fn (GatePass $pass): bool => $pass->isOfficeWork()
            && ! $pass->isEarlyLeave()
            && $pass->isOpenOuting()
            && in_array($pass->status, [GatePass::STATUS_APPROVED, GatePass::STATUS_EXPIRED], true));

        if ($openOfficeStillOut && $resolvedOut === null && $day?->minutes_worked !== null) {
            return (int) $day->minutes_worked;
        }

        $closed = $sessions->filter(fn (array $session) => ($session['out'] ?? null) !== null)->values();
        if ($closed->count() >= 2) {
            return (int) $closed->sum('minutes');
        }

        $personalCut = $this->personalCutMinutesForDay($employee, $date, $dayPasses);
        $closedMinutes = (int) $closed->sum('minutes');

        // Reconcile un-rebuilt second session or trailing OUT punch when final OUT occurred after Session 1.
        if ($closed->count() === 1 && $resolvedOut !== null && $closed->first()['out'] instanceof Carbon) {
            $firstOut = $closed->first()['out']->copy()->timezone('Asia/Kolkata');
            $nextInPunch = null;
            if ($resolvedOut->greaterThan($firstOut) && $punches !== null) {
                $nextInPunch = $punches->first(function (AttendancePunch $punch) use ($firstOut): bool {
                    $at = $punch->punched_at?->copy()->timezone('Asia/Kolkata');

                    return $at !== null
                        && $at->greaterThan($firstOut)
                        && $punch->device?->punch_role !== Device::ROLE_OUT
                        && $punch->direction === 'in';
                });
                if ($nextInPunch?->punched_at) {
                    $nextIn = $nextInPunch->punched_at->copy()->timezone('Asia/Kolkata');
                    if ($resolvedOut->greaterThan($nextIn)) {
                        return $closedMinutes + (int) round($nextIn->diffInMinutes($resolvedOut, true));
                    }
                }
            }

            if ($day?->source !== 'manual' && $inAt !== null && $resolvedOut->greaterThan($firstOut) && $nextInPunch === null) {
                return max(0, (int) round($inAt->diffInMinutes($resolvedOut, true)) - $personalCut);
            }

            if ($day !== null && $day->minutes_worked !== null && (int) $day->minutes_worked > 0 && $day->minutes_personal > 0 && $personalCut > 0) {
                return (int) $day->minutes_worked;
            }

            return max(0, $closedMinutes - $personalCut);
        }

        if ($inAt !== null && $resolvedOut !== null && $resolvedOut->greaterThan($inAt)) {
            $span = (int) round($inAt->diffInMinutes($resolvedOut, true));

            return max(0, $span - $personalCut);
        }

        return null;
    }

    /**
     * Sum personal cutoff minutes (outside break window) for returned non-no-cutoff personal gate passes on this date.
     *
     * @param  Collection<int, GatePass>  $dayPasses
     */
    protected function personalCutMinutesForDay(Employee $employee, Carbon $date, Collection $dayPasses): int
    {
        $hours = app(\App\Services\Operations\WorkHourResolver::class);
        $clocks = $hours->breakClocks($employee, $date);
        $personal = 0;

        foreach ($dayPasses as $pass) {
            if ($pass->isOfficeWork() || $pass->no_cutoff || ! $pass->out_at || ! $pass->in_at) {
                continue;
            }
            $left = $pass->out_at->copy()->timezone('Asia/Kolkata');
            $back = $pass->in_at->copy()->timezone('Asia/Kolkata');
            if ($back->lessThanOrEqualTo($left)) {
                continue;
            }
            $personal += $hours->minutesOutsideBreak($left, $back, $clocks['start'], $clocks['end']);
        }

        return $personal;
    }

    /**
     * Hide a pass-out clock only while it is still an unclosed, unexpired return pass OR a stale
     * mid-day pass exit before the employee returned, with no subsequent shift-out punch.
     *
     * @param  Collection<int, GatePass>  $dayPasses
     */
    protected function matchesSuppressedReturnOut(Carbon $candidate, Collection $dayPasses): bool
    {
        $now = now('Asia/Kolkata');
        $minute = $candidate->copy()->timezone('Asia/Kolkata')->format('Y-m-d H:i');

        return $dayPasses->contains(function (GatePass $pass) use ($now, $candidate, $minute): bool {
            if ($pass->isEarlyLeave() || $pass->out_at === null) {
                return false;
            }
            if ($pass->out_at->copy()->timezone('Asia/Kolkata')->format('Y-m-d H:i') !== $minute) {
                return false;
            }

            if ($pass->in_at !== null) {
                return $candidate->lessThanOrEqualTo($pass->in_at->copy()->timezone('Asia/Kolkata'));
            }

            return $pass->isApproved()
                && $pass->expires_at !== null
                && $pass->expires_at->greaterThan($now);
        });
    }

    protected function statusMeta(?string $status): array
    {
        $labels = [
            'present' => 'Present',
            'late' => 'Late',
            'half_day' => 'Half day',
            'absent' => 'Absent',
            'on_leave' => 'On leave',
            'holiday' => 'Holiday',
            'weekly_off' => 'Weekly off',
            'unmarked' => 'Unmarked',
        ];
        $classes = [
            'present' => 'ok',
            'late' => 'wn',
            'half_day' => 'wn',
            'absent' => 'er',
            'on_leave' => 'ac',
            'holiday' => 'ac',
            'weekly_off' => '',
            'unmarked' => 'wn',
        ];
        $key = $status ?: 'pending';

        return [
            'label' => $labels[$key] ?? 'Not calculated',
            'class' => $classes[$key] ?? '',
        ];
    }

    protected function workedLabel(mixed $minutes): string
    {
        if ($minutes === null || $minutes === '') {
            return '—';
        }

        $minutes = (int) $minutes;
        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;

        return $hours > 0 ? sprintf('%dh %02dm', $hours, $rest) : sprintf('%dm', $rest);
    }
}
