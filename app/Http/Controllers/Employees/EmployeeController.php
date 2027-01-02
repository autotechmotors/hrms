<?php

namespace App\Http\Controllers\Employees;

use App\Http\Controllers\Concerns\GuardsCompany;
use App\Http\Controllers\Controller;
use App\Http\Requests\EmployeeRequest;
use App\Models\AttendanceDay;
use App\Models\Company;
use App\Models\Department;
use App\Models\Device;
use App\Models\DeviceTerminalUser;
use App\Models\Employee;
use App\Models\EmployeeCredential;
use App\Models\EmployeeCustomField;
use App\Models\EmployeeType;
use App\Models\EmploymentStatus;
use App\Models\Role;
use App\Services\AccessScope;
use App\Support\PageSize;
use App\Services\Devices\EmployeePush;
use App\Services\Devices\FaceAccess;
use App\Services\Devices\HikvisionCredentials;
use App\Services\Employees\DepartmentAssignmentService;
use App\Services\Employees\EmployeeBlocker;
use App\Services\Employees\EmployeeExporter;
use App\Services\Employees\EmployeeImporter;
use App\Services\Employees\EmployeeLoginService;
use App\Services\Employees\EmployeeRemover;
use App\Services\Employees\EmployeeService;
use App\Services\Operations\WorkHourResolver;
use App\Services\Workspace;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EmployeeController extends Controller
{
    use GuardsCompany;

    private bool $salaryJoined = false;

    public function __construct(
        private readonly EmployeeService $employees,
        private readonly EmployeeImporter $importer,
        private readonly EmployeeExporter $exporter,
        private readonly EmployeeRemover $remover,
        private readonly WorkHourResolver $hours,
    ) {}

    public function index(Request $request, HikvisionCredentials $credentials): View
    {
        $this->authorize('viewAny', Employee::class);

        $mobileList = $this->mobileDirectory($request);
        if ($mobileList) {
            $request->merge(['blocked' => '0', 'per_page' => '12', 'biometric_sync' => '']);
        } elseif ($request->filled('blocked') && ! app(AccessScope::class)->seesInactiveInDirectory($request->user())) {
            $request->merge(['blocked' => '0']);
        }
        $listReturnUrl = $this->storeEmployeesReturnUrl($request);
        $isPartial = $request->ajax() || $request->boolean('partial');
        // Full page load always clears unlock — refresh / new visit must enter the code again.
        if (! $isPartial) {
            $request->session()->forget('employees_list_dev_mode');
        }

        $devSalary = ! $mobileList && $isPartial && $request->session()->get('employees_list_dev_mode') === true;
        $fresh = $request->boolean('refresh_devices');
        if ($mobileList) {
            [$employees, $salaryAnalytics] = $this->filteredEmployees($request);
            $deviceParity = $credentialCounts = [];
        } else {
            [$employees, $deviceParity, $credentialCounts, $salaryAnalytics] = $this->filteredEmployeesWithParity($request, $credentials, $fresh, $devSalary);
        }
        $canEdit = $request->user()->hasPermission('employees.edit');
        $canDelete = $request->user()->hasPermission('employees.delete');
        $canBlock = $canEdit;
        $canSalary = $request->user()->hasPermission('salary.view');
        $canBiometrics = $request->user()->hasPermission('employees.biometrics');
        $canImportExport = $request->user()->hasPermission('employees.import_export');
        $canViewCredentials = \App\Support\PayAccess::canViewEmployeeCredentials($request->user());
        $isManagerView = $this->isManagerEmployeeListView($request->user());
        $credentialSlots = $mobileList ? [] : $this->credentialSlots($employees->getCollection());
        $assignedCounts = $mobileList ? [] : $this->assignedCounts($request->user(), $employees->getCollection());
        $visibleParentIds = $mobileList ? [] : $this->visibleParentIds($request->user(), $employees->getCollection());

        if ($isPartial) {
            return view($mobileList ? 'employees._mobile-list' : 'employees._list', [
                'employees' => $employees,
                'listReturnUrl' => $listReturnUrl,
                'canEdit' => $canEdit,
                'canDelete' => $canDelete,
                'canBlock' => $canBlock,
                'canBiometrics' => $canBiometrics,
                'canSalary' => $canSalary,
                'canViewCredentials' => $canViewCredentials,
                'isManagerView' => $isManagerView,
                'devSalary' => $devSalary,
                'salaryAnalytics' => $salaryAnalytics,
                'credentialCounts' => $credentialCounts,
                'credentialSlots' => $credentialSlots,
                'deviceParity' => $deviceParity,
                'assignedCounts' => $assignedCounts,
                'visibleParentIds' => $visibleParentIds,
            ]);
        }

        $multiCompany = Company::query()->visibleTo($request->user())->count() > 1;

        return view('employees.index', [
            'mobileList' => $mobileList,
            'employees' => $employees,
            'listReturnUrl' => $listReturnUrl,
            'canEdit' => $canEdit,
            'canDelete' => $canDelete,
            'canBlock' => $canBlock,
            'canBiometrics' => $canBiometrics,
            'canImportExport' => $canImportExport,
            'canSalary' => $canSalary,
            'canViewCredentials' => $canViewCredentials,
            'isManagerView' => $isManagerView,
            'devSalary' => false,
            'salaryAnalytics' => null,
            'departments' => Department::query()->visibleTo($request->user())->orderBy('name')->get(),
            'roles' => $this->filterRoleOptions($request),
            'statuses' => EmploymentStatus::query()->visibleTo($request->user())->orderBy('name')->get(),
            'assignRoles' => Role::query()
                ->where('is_active', true)
                ->when(! $request->user()->isSuperAdmin(), fn ($query) => $query->where('slug', '!=', 'super-admin'))
                ->orderBy('name')
                ->get(['id', 'name', 'slug', 'has_parent', 'has_child']),
            'multiCompany' => $multiCompany,
            'credentialCounts' => $credentialCounts,
            'credentialSlots' => $credentialSlots,
            'deviceParity' => $deviceParity,
            'assignedCounts' => $assignedCounts,
            'visibleParentIds' => $visibleParentIds,
            'terminals' => $mobileList ? collect() : Device::query()->visibleTo($request->user())->orderBy('name')->get()->filter->isHikvision()->values(),
        ]);
    }

    public function unlockDevMode(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Employee::class);

        $expected = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) config('app.employees_dev_code')) ?? '');
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $request->input('code', '')) ?? '');

        if ($expected === '' || strlen($expected) !== 6 || strlen($code) !== 6 || ! hash_equals($expected, $code)) {
            return response()->json(['ok' => false, 'message' => 'Invalid code'], 422);
        }

        $request->session()->put('employees_list_dev_mode', true);

        return response()->json(['ok' => true]);
    }

    public function lockDevMode(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Employee::class);
        $request->session()->forget('employees_list_dev_mode');

        return response()->json(['ok' => true]);
    }

    public function create(): View
    {
        $this->authorize('create', Employee::class);

        return view('employees.form', $this->formData(null));
    }

    public function store(EmployeeRequest $request): RedirectResponse
    {
        $this->authorize('create', Employee::class);
        $times = $this->validateTimes($request);
        $employee = $this->employees->create(
            $request->safe()->except(['photograph', 'remove_photo']),
            $request->user(),
            $request->file('photograph'),
        );
        $employee->refresh();
        if ($request->hasFile('photograph')) {
            $this->refreshFaceCredentialFromPhoto($employee);
        }
        if ($times) {
            $this->hours->saveForEmployee($employee, $times);
        }

        [$flash, $message] = $this->terminalMessage($employee, false);
        $employee->refresh();

        return redirect()
            ->route('employees.show', $employee)
            ->with($flash, $message)
            ->with('login', filled($employee->generated_password) ? [
                'employee_id' => $employee->employee_code,
                'password' => $employee->generated_password,
                'name' => $employee->full_name,
            ] : null);
    }

    public function show(Employee $employee, HikvisionCredentials $credentials): View
    {
        $this->authorize('view', $employee);
        $employee->load([
            'department.workHour', 'workHour', 'employeeType', 'role',
            'employmentStatus', 'manager.role', 'documents', 'events', 'exits.employmentStatus',
            'bankAccounts', 'activeBankAccount', 'latestExit.employmentStatus', 'customValues.field',
            'salaries.structure', 'rents.creator', 'currentRent',
        ]);

        $attendanceRows = null;
        $user = request()->user();
        $canViewBank = \App\Support\PayAccess::canViewBank($user, $employee)
            || \App\Support\PayAccess::canAddBank($user, $employee)
            || \App\Support\PayAccess::canEditBank($user, $employee);
        $canAddBank = \App\Support\PayAccess::canAddBank($user, $employee);
        $canEditBank = \App\Support\PayAccess::canEditBank($user, $employee);
        $canViewDocuments = \App\Support\PayAccess::canViewDocuments($user, $employee);
        $canAddDocuments = \App\Support\PayAccess::canAddDocuments($user, $employee);
        $canDeleteDocuments = \App\Support\PayAccess::canDeleteDocuments($user, $employee);
        if ($canViewBank) {
            $employee->bankAccounts->each->makeVisible('account_number');
            $employee->activeBankAccount?->makeVisible('account_number');
        }
        if ($user->hasPermission('attendance.view') && app(AccessScope::class)->canAccessEmployee($user, $employee)) {
            $month = now('Asia/Kolkata')->startOfMonth();
            $attendance = app(\App\Http\Controllers\Operations\AttendanceController::class);
            $attendance->ensureMonth($employee, $month);
            $attendance->ensureMonth($employee, $month->copy()->subMonth());
            $stored = AttendanceDay::query()
                ->where('employee_id', $employee->id)
                ->whereDate('work_date', '<=', now()->toDateString())
                ->orderByDesc('work_date')
                ->limit(31)
                ->get()
                ->keyBy(fn (AttendanceDay $day) => $day->work_date->toDateString());
            $today = now()->toDateString();
            $attendanceRows = collect([['date' => $today, 'day' => $stored->get($today)]]);
            foreach ($stored as $date => $day) {
                if ($date !== $today) {
                    $attendanceRows->push(['date' => $date, 'day' => $day]);
                }
            }
        }

        $showHoursPay = $user->hasAnyPermission(['salary.view', 'salary.manage', 'employees.edit', 'attendance.view', 'employee_rent.view', 'employee_rent.edit'])
            || app(\App\Services\Operations\ShiftSchedule::class)->canAssign($user, $employee)
            || (int) ($user->employee?->id ?? 0) === (int) $employee->id;
        $hoursPayDetail = $showHoursPay
            ? app(\App\Http\Controllers\Operations\HoursPayController::class)->detailFor(request(), $employee)
            : null;
        $assignedSummary = $this->assignedCounts($user, collect([$employee]))[$employee->id] ?? ['direct' => 0, 'total' => 0];

        return view('employees.show', [
            'employee' => $employee,
            'customFields' => EmployeeCustomField::query()->where('company_id', $employee->company_id)->where('is_active', true)->orderBy('sort_order')->get(),
            'exitStatuses' => EmploymentStatus::query()->where('company_id', $employee->company_id)->where('is_exit', true)->where('is_active', true)->orderBy('name')->get(),
            'canViewAccount' => $canViewBank,
            'canManageBank' => $canAddBank || $canEditBank,
            'canAddBank' => $canAddBank,
            'canEditBank' => $canEditBank,
            'canViewDocuments' => $canViewDocuments,
            'canAddDocuments' => $canAddDocuments,
            'canDeleteDocuments' => $canDeleteDocuments,
            'canEditCredentials' => \App\Support\PayAccess::canEditEmployeeCredentials($user),
            'canViewCredentials' => \App\Support\PayAccess::canViewEmployeeCredentials($user) || ((int) ($user->employee?->id ?? 0) === (int) $employee->id),
            'canBiometrics' => $user->hasPermission('employees.biometrics'),
            'canExits' => $user->hasPermission('employees.exits'),
            'canEditRent' => \App\Support\PayAccess::canEditRent($user, $employee),
            'activeBank' => $employee->activeBankAccount,
            'attendanceRows' => $attendanceRows,
            'hoursPayDetail' => $hoursPayDetail,
            'assignedSummary' => $assignedSummary,
            'advanceHistory' => (
                $user->hasAnyPermission(['advances.view', 'advances.manage', 'advances.decide', 'salary.view', 'salary.manage'])
                && (
                    ! \App\Support\PayAccess::staffLogin($user)
                    || (int) $user->employee?->id === (int) $employee->id
                    || $user->hasAnyPermission(['advances.manage', 'advances.decide', 'salary.manage'])
                )
            )
                ? app(\App\Services\Operations\AdvanceRecoveryService::class)->historyFor($employee)
                : null,
            'times' => $this->hours->editor($employee),
            'deviceParity' => $credentials->deviceParity([$employee], [$employee->id => $this->countsFor($employee)])[$employee->id] ?? null,
        ]);
    }

    public function updateTimes(Request $request, Employee $employee): JsonResponse
    {
        $this->authorize('update', $employee);
        $times = $this->validateTimes($request);
        if (! $times) {
            throw ValidationException::withMessages([
                'weekday_start' => 'Enter the Monday to Saturday start.',
            ]);
        }
        $this->hours->saveForEmployee($employee, $times);
        $employee->unsetRelation('workHour');
        $employee->load(['department.workHour', 'workHour']);
        app(\App\Services\GatePass\OutDoorAuthorizationService::class)->syncEmployeeSafely($employee);

        return response()->json([
            'message' => 'Working times saved for '.$employee->full_name.'.',
            'html' => view('employees._times', [
                'employee' => $employee,
                'times' => $this->hours->editor($employee),
                'canEditTimes' => true,
                'standalone' => true,
            ])->render(),
        ]);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function terminalMessage(Employee $employee, bool $updated): array
    {
        $saved = $updated ? 'Employee updated.' : 'Employee saved.';
        $push = app(EmployeePush::class);
        try {
            $pushed = $push->saveToTerminals($employee);
        } catch (RuntimeException $exception) {
            return ['warning', $saved.' The face terminal did not add them: '.$exception->getMessage()];
        }
        $errors = $push->lastErrors();
        $hikvisionCount = Device::query()
            ->where('company_id', $employee->company_id)
            ->get()
            ->filter(fn (Device $device) => $device->isHikvision())
            ->count();
        if ($errors !== []) {
            $note = $pushed > 0
                ? ' Synced to '.$pushed.' of '.$hikvisionCount.' terminals; failed on: '.implode('; ', $errors)
                : ' Face terminals could not be updated: '.implode('; ', $errors);

            return ['warning', $saved.$note];
        }
        if ($pushed < 1) {
            return ['success', $saved];
        }
        if ($hikvisionCount > 0) {
            return ['success', $saved.' Synced to all '.$hikvisionCount.' face '.($hikvisionCount === 1 ? 'terminal' : 'terminals').'.'];
        }

        return ['success', $updated
            ? 'Employee updated. The terminal will refresh the name and photo on its next poll.'
            : 'Employee saved. The terminal will add the name and photo on its next poll.'];
    }

    public function collectCredential(Request $request, Employee $employee): JsonResponse
    {
        $this->authorize('update', $employee);
        set_time_limit(90);
        $data = $request->validate([
            'kind' => ['required', 'in:face,finger,card,password'],
            'password' => ['required_if:kind,password', 'nullable', 'regex:/^\d{4,8}$/'],
            'device_id' => ['required', 'integer'],
        ]);
        $device = null;
        if (! empty($data['device_id'])) {
            $device = Device::query()->visibleTo($request->user())->whereKey($data['device_id'])->first();
            if (! $device || ! $device->isHikvision() || (int) $device->company_id !== (int) $employee->company_id) {
                return response()->json(['message' => 'Choose a face terminal.'], 422);
            }
        }
        $result = app(EmployeePush::class)->collect($employee, $data['kind'], $data['password'] ?? null, $device);
        if ($result['devices'] === 0) {
            return response()->json(['message' => $result['message']], 422);
        }
        app(HikvisionCredentials::class)->forgetParityCache($employee);

        return response()->json([
            'message' => $result['message'],
            'counts' => $this->countsFor($employee),
            'slots' => $this->slotsFor($employee),
        ]);
    }

    public function destroyCredential(Employee $employee, EmployeeCredential $credential): JsonResponse
    {
        $this->authorize('update', $employee);
        abort_unless((int) $credential->employee_id === (int) $employee->id, 404);
        set_time_limit(60);
        try {
            $result = app(EmployeePush::class)->removeCredential($employee, $credential);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
        app(HikvisionCredentials::class)->forgetParityCache($employee);

        return response()->json([
            'message' => $result['message'],
            'counts' => $this->countsFor($employee),
            'slots' => $this->slotsFor($employee),
        ]);
    }

    public function syncBiometrics(Employee $employee, HikvisionCredentials $credentials): JsonResponse
    {
        abort_unless(request()->user()->hasPermission('employees.biometrics'), 403);
        $this->authorize('view', $employee);

        return $this->runBiometricSync($employee, $credentials);
    }

    public function credentialState(Employee $employee): JsonResponse
    {
        $this->authorize('view', $employee);

        return response()->json([
            'counts' => $this->countsFor($employee),
            'slots' => $this->slotsFor($employee),
        ]);
    }

    public function edit(Employee $employee): View
    {
        $request = request();
        $user = $request->user();
        $canFullEdit = $user->hasPermission('employees.edit');
        $canRentOnlyEdit = ! $canFullEdit && \App\Support\PayAccess::canEditRent($user, $employee);
        if (! $canFullEdit && ! $canRentOnlyEdit) {
            $this->authorize('update', $employee);
        }
        abort_unless(app(\App\Services\AccessScope::class)->canAccessEmployee($user, $employee), 404);

        $returnTo = $this->resolveEmployeesReturnUrl($request);
        if ($request->has('return_to')) {
            $explicit = $this->sanitizeEmployeesReturnUrl((string) $request->query('return_to'), $request);
            if ($explicit !== null) {
                $request->session()->put($this->listReturnSessionKey(), $explicit);
            }
        }

        return view('employees.form', $this->formData($employee, $returnTo));
    }

    public function update(EmployeeRequest $request, Employee $employee): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        $canFullEdit = $user->hasPermission('employees.edit');
        $canRentOnlyEdit = ! $canFullEdit && \App\Support\PayAccess::canEditRent($user, $employee);
        if (! $canFullEdit && ! $canRentOnlyEdit) {
            $this->authorize('update', $employee);
        }
        abort_unless(app(\App\Services\AccessScope::class)->canAccessEmployee($user, $employee), 404);

        if ($canRentOnlyEdit) {
            $payChanges = $request->validate([
                'pay_changes' => ['sometimes', 'array'],
                'pay_changes.rent' => ['sometimes', 'string', 'max:1000'],
            ])['pay_changes'] ?? [];

            if (isset($payChanges['rent'])) {
                DB::transaction(function () use ($request, $employee, $payChanges): void {
                    $this->savePayChanges($request, $employee, ['rent' => $payChanges['rent']]);
                });
                $message = 'Monthly rent updated for '.$employee->full_name.'.';
            } else {
                $message = 'No rent changes submitted.';
            }

            $returnTo = $this->resolveEmployeesReturnUrl($request, $request->input('return_to'));
            if ($request->expectsJson() || $request->ajax()) {
                $request->session()->flash('success', $message);

                return response()->json([
                    'message' => $message,
                    'toast' => 'success',
                    'redirect' => $returnTo,
                ]);
            }

            return redirect()->to($returnTo)->with('success', $message);
        }
        $times = $this->validateTimes($request);
        $oldCode = (string) $employee->employee_code;
        $canEditCreds = \App\Support\PayAccess::canEditEmployeeCredentials($request->user());
        $payload = $request->safe()->except(['photograph', 'remove_photo']);
        if (! $canEditCreds) {
            unset($payload['employee_code'], $payload['login_password']);
        }
        $photo = $canEditCreds ? $request->file('photograph') : null;
        $payChanges = $request->validate([
            'pay_changes' => ['sometimes', 'array'],
            'pay_changes.hours' => ['sometimes', 'string', 'max:4000'],
            'pay_changes.salary' => ['sometimes', 'string', 'max:1000'],
            'pay_changes.rent' => ['sometimes', 'string', 'max:1000'],
            'pay_changes.shift' => ['sometimes', 'array', 'max:24'],
            'pay_changes.shift.*' => ['string', 'max:8000'],
        ])['pay_changes'] ?? [];
        if ($payChanges === []) {
            $this->employees->update(
                $employee,
                $payload,
                $request->user(),
                $photo,
            );
        } else {
            DB::transaction(function () use ($employee, $payload, $request, $photo, $payChanges): void {
                $this->employees->update($employee, $payload, $request->user(), $photo);
                $this->savePayChanges($request, $employee, $payChanges);
            });
        }
        $employee->refresh();
        if ($oldCode !== '' && strcasecmp($oldCode, (string) $employee->employee_code) !== 0) {
            $devices = Device::query()->where('company_id', $employee->company_id)->get();
            app(EmployeePush::class)->drop($devices, $oldCode);
        }
        if ($photo) {
            $this->refreshFaceCredentialFromPhoto($employee);
        }
        if ($times) {
            $this->hours->saveForEmployee($employee, $times);
        }
        $outSyncError = app(\App\Services\GatePass\OutDoorAuthorizationService::class)->syncEmployeeSafely($employee);

        [$flash, $message] = $this->terminalMessage($employee, true);
        if ($outSyncError !== null) {
            $flash = 'warning';
            $message .= ' OUT door access queued for retry: '.$outSyncError;
        }
        $returnTo = $this->resolveEmployeesReturnUrl($request, $request->input('return_to'));

        if ($request->expectsJson() || $request->ajax()) {
            $request->session()->flash($flash, $message);

            return response()->json([
                'message' => $message,
                'toast' => $flash,
                'redirect' => $returnTo,
            ]);
        }

        return redirect()->to($returnTo)->with($flash, $message);
    }

    /**
     * Save the edited Hours & pay cards through their own actions and permissions.
     *
     * @param  array{hours?: string, salary?: string, shift?: list<string>}  $changes
     */
    private function savePayChanges(Request $request, Employee $employee, array $changes): void
    {
        $user = $request->user();
        $sub = function (string $query) use ($request): Request {
            parse_str($query, $input);
            unset($input['_token'], $input['_method']);
            $input = \Illuminate\Support\Arr::map($input, fn ($value) => $value === '' ? null : $value);
            $copy = Request::create($request->url(), 'POST', $input);
            $copy->headers->set('Accept', 'application/json');
            $copy->headers->set('X-Requested-With', 'XMLHttpRequest');
            $copy->setUserResolver($request->getUserResolver());
            $copy->setRouteResolver($request->getRouteResolver());
            if ($request->hasSession()) {
                $copy->setLaravelSession($request->session());
            }

            return $copy;
        };

        $hours = app(\App\Http\Controllers\Operations\HoursPayController::class);
        try {
            if (isset($changes['hours'])) {
                abort_unless($user->hasPermission('salary.manage') || app(\App\Services\Operations\ShiftSchedule::class)->canAssign($user, $employee), 403);
                $hours->storeEmployeeHours($sub($changes['hours']), $employee->fresh());
            }
            $months = collect($changes['shift'] ?? [])
                ->map($sub)
                ->sortBy(fn (Request $month) => ((int) $month->input('year')) * 100 + (int) $month->input('month'));
            foreach ($months as $month) {
                app(EmployeeShiftController::class)->update($month, $employee->fresh());
            }
            if (isset($changes['salary'])) {
                abort_unless($user->hasPermission('salary.manage'), 403);
                $response = $hours->storeEmployeeSalary($sub($changes['salary']), $employee->fresh());
                if ($response->getStatusCode() >= 400) {
                    throw ValidationException::withMessages(['pay' => $response->getData(true)['message'] ?? 'Could not save salary.']);
                }
            }
            if (isset($changes['rent'])) {
                abort_unless(\App\Support\PayAccess::canEditRent($user, $employee), 403);
                $response = $hours->storeEmployeeRent($sub($changes['rent']), $employee->fresh());
                if ($response->getStatusCode() >= 400) {
                    throw ValidationException::withMessages(['pay' => $response->getData(true)['message'] ?? 'Could not save rent.']);
                }
            }
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages([
                'pay' => collect($exception->errors())->flatten()->first() ?? 'Could not save working hours and salary.',
            ]);
        }
    }

    public function checkCode(Request $request): JsonResponse
    {
        abort_unless(
            $request->user()->hasPermission('employees.create') || $request->user()->hasPermission('employees.edit'),
            403,
        );

        $raw = trim((string) $request->query('code', ''));
        $ignoreId = $request->integer('ignore');
        $workspaceCompanyId = app(Workspace::class)->company($request->user())?->id;
        $companyId = $ignoreId > 0
            ? (Employee::query()->whereKey($ignoreId)->value('company_id') ?? $workspaceCompanyId)
            : $workspaceCompanyId;

        if ($raw === '') {
            return response()->json([
                'available' => true,
                'message' => $ignoreId > 0
                    ? __('Current ID will remain unchanged unless a new code is entered.')
                    : __('Leave blank to auto-generate an employee ID.'),
                'department_match' => null,
            ]);
        }

        if (! preg_match('/^[A-Za-z0-9_-]{1,40}$/', $raw)) {
            return response()->json([
                'available' => false,
                'message' => __('Employee ID may only contain letters, numbers, hyphens, and underscores (max 40 characters).'),
                'department_match' => null,
            ]);
        }

        $conflict = Employee::query()
            ->when($companyId, fn ($q) => $q->where('company_id', (int) $companyId))
            ->whereRaw('LOWER(employee_code) = ?', [mb_strtolower($raw)])
            ->when($ignoreId > 0, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->first(['id', 'first_name', 'middle_name', 'last_name', 'employee_code']);

        $departmentMatch = $this->departmentPayload((int) ($companyId ?? 0), $raw);

        if ($conflict) {
            return response()->json([
                'available' => false,
                'message' => __('Employee ID ":code" is already assigned to :name.', [
                    'code' => $conflict->employee_code,
                    'name' => $conflict->full_name,
                ]),
                'department_match' => $departmentMatch,
            ]);
        }

        return response()->json([
            'available' => true,
            'message' => __('Employee ID is available.'),
            'department_match' => $departmentMatch,
        ]);
    }

    public function resolveDepartment(Request $request): JsonResponse
    {
        abort_unless(
            $request->user()->hasPermission('employees.create') || $request->user()->hasPermission('employees.edit'),
            403,
        );

        $ignoreId = $request->integer('ignore');
        $workspaceCompanyId = app(Workspace::class)->company($request->user())?->id;
        $companyId = $ignoreId > 0
            ? (Employee::query()->whereKey($ignoreId)->value('company_id') ?? $workspaceCompanyId)
            : ($request->integer('company_id') ?: $workspaceCompanyId);

        $raw = (string) $request->query('code', '');

        return response()->json([
            'department_match' => $this->departmentPayload((int) ($companyId ?? 0), $raw),
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function departmentPayload(int $companyId, string $code): ?array
    {
        if ($companyId <= 0 || trim($code) === '') {
            return null;
        }

        $match = app(DepartmentAssignmentService::class)->resolveMatch($companyId, $code);

        return [
            'normalized_code' => $match['normalized_code'],
            'matched' => $match['matched'],
            'is_fallback' => $match['is_fallback'],
            'department_id' => $match['department_id'],
            'department_name' => $match['department']?->name,
            'pattern_label' => $match['pattern_label'],
        ];
    }

    private function refreshFaceCredentialFromPhoto(Employee $employee): void
    {
        if (! filled($employee->photograph_path) || ! Storage::disk('local')->exists($employee->photograph_path)) {
            return;
        }

        $bytes = Storage::disk('local')->get($employee->photograph_path);
        $jpeg = is_string($bytes) ? app(\App\Services\Devices\HikvisionEnroll::class)->toJpeg($bytes) : null;
        if (! is_string($jpeg) || $jpeg === '' || ! EmployeeCredential::query()->where('employee_id', $employee->id)->where('kind', 'face')->exists()) {
            return;
        }

        EmployeeCredential::query()->where('employee_id', $employee->id)->where('kind', 'face')->where('slot', '!=', '0')->delete();
        EmployeeCredential::query()->updateOrCreate(
            ['employee_id' => $employee->id, 'kind' => 'face', 'slot' => '0'],
            ['content' => base64_encode($jpeg)],
        );
    }

    public function toggleBlocked(Request $request, Employee $employee, EmployeeBlocker $blocker): JsonResponse|RedirectResponse
    {
        $this->authorize('update', $employee);

        $block = $request->boolean('is_blocked', ! $employee->is_blocked);
        $refusal = match (true) {
            ! $block => null,
            (int) $employee->user_id === (int) $request->user()->id => 'You cannot block your own login.',
            (bool) $employee->user?->isSuperAdmin() && ! $request->user()->isSuperAdmin() => 'Only a Super Admin can block a Super Admin.',
            default => null,
        };
        if ($refusal !== null) {
            return $request->ajax()
                ? response()->json(['message' => $refusal], 422)
                : back()->with('error', $refusal);
        }

        $missed = 0;
        if ($block) {
            $missed = $blocker->block($employee);
        } elseif ($employee->is_blocked) {
            $missed = $blocker->unblock($employee);
        }
        $employee->refresh();

        $message = $block
            ? 'Employee blocked. IN, OUT and login are suspended.'
            : 'Employee unblocked. IN and OUT are open again.';
        if ($missed > 0) {
            $message .= ' '.$missed.' terminal(s) did not answer yet.';
        }

        if ($request->ajax()) {
            return response()->json([
                'message' => $message,
                'is_blocked' => (bool) $employee->is_blocked,
                'in_suspended' => (bool) $employee->in_suspended,
                'out_door_closed' => (bool) $employee->out_door_closed,
            ]);
        }

        return back()->with('success', $message);
    }

    public function bulkBiometrics(Request $request, HikvisionCredentials $credentials): JsonResponse
    {
        $this->authorize('viewAny', Employee::class);
        abort_unless($request->user()->hasPermission('employees.biometrics'), 403);

        $request->validate([
            'preview' => ['sometimes', 'boolean'],
            'ids' => ['required_without:preview', 'array', 'max:1'],
            'ids.*' => ['integer'],
        ]);

        if ($request->boolean('preview')) {
            $ids = $this->scopedEmployeeListQuery($request, $credentials)
                ->orderBy('employee_code')
                ->limit(2000)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

            return response()->json(['ids' => $ids]);
        }

        $employee = $this->employeeListQuery($request)
            ->whereIn('id', $request->input('ids', []))
            ->first();
        if (! $employee || ! $request->user()->can('update', $employee)) {
            return response()->json(['message' => 'That person could not be synced.'], 422);
        }

        return $this->runBiometricSync($employee, $credentials, ['id' => $employee->id]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function runBiometricSync(Employee $employee, HikvisionCredentials $credentials, array $extra = []): JsonResponse
    {
        set_time_limit(120);
        try {
            $result = $credentials->syncEmployee($employee);
        } catch (RuntimeException $exception) {
            return response()->json([
                'message' => $exception->getMessage() ?: 'The face and fingerprint could not be synced.',
            ], 422);
        } catch (\Throwable) {
            return response()->json(['message' => 'The face and fingerprint could not be synced. Try again.'], 422);
        }

        $counts = $this->countsFor($employee);

        return response()->json(array_merge([
            'message' => $result['message'],
            'counts' => $counts,
            'parity' => $credentials->deviceParity([$employee], [$employee->id => $counts], true)[$employee->id] ?? null,
        ], $extra));
    }

    public function bulkDoors(Request $request, FaceAccess $faces): JsonResponse
    {
        $this->authorize('viewAny', Employee::class);
        abort_unless($request->user()->hasPermission('employees.biometrics'), 403);

        $data = $request->validate([
            'field' => ['required', 'in:in_suspended,out_door_closed'],
            'value' => ['required', 'boolean'],
            'preview' => ['sometimes', 'boolean'],
            'ids' => ['required_without:preview', 'array', 'max:40'],
            'ids.*' => ['integer'],
        ]);
        $field = $data['field'];
        $next = $request->boolean('value');
        $inDoor = $field === 'in_suspended';

        if ($request->boolean('preview')) {
            $ids = $this->employeeListQuery($request)
                ->orderBy('employee_code')
                ->limit(2000)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

            return response()->json(['ids' => $ids]);
        }

        $employees = $this->employeeListQuery($request)
            ->whereIn('id', $request->input('ids', []))
            ->orderBy('employee_code')
            ->get();

        if (function_exists('set_time_limit')) {
            set_time_limit(120);
        }

        $updated = 0;
        $failed = 0;
        $rows = [];
        foreach ($employees as $employee) {
            // A blocked person is only opened again by unblocking.
            if (! $request->user()->can('update', $employee) || ($employee->is_blocked && ! $next)) {
                $failed++;

                continue;
            }
            $previous = (bool) $employee->{$field};
            $previousForced = (bool) $employee->out_door_forced;
            $previousOpened = $employee->in_opened_at;
            try {
                $employee->update($inDoor
                    ? ['in_suspended' => $next, 'in_opened_at' => $next ? null : now()]
                    : ['out_door_forced' => $next, 'out_door_closed' => $next]);
                if (! $inDoor) {
                    $next ? FaceAccess::clearOutOpen($employee) : FaceAccess::holdOutOpen($employee);
                }
                $faces->forgetDoorState($employee);
                $fresh = $employee->fresh() ?? $employee;
                $inDoor ? $faces->syncIn($fresh) : $faces->syncNow($fresh, null, 'realtime');
                $employee->refresh();
            } catch (\Throwable) {
                $employee->update($inDoor
                    ? [$field => $previous, 'in_opened_at' => $previousOpened]
                    : ['out_door_forced' => $previousForced, 'out_door_closed' => $previous]);
                if (! $inDoor && ! $next) {
                    FaceAccess::clearOutOpen($employee);
                }
                $failed++;

                continue;
            }
            $updated++;
            $rows[] = [
                'id' => $employee->id,
                $field => (bool) $employee->{$field},
                'in_suspended' => (bool) $employee->in_suspended,
                'out_door_closed' => (bool) $employee->out_door_closed,
            ];
        }

        $label = match ($field) {
            'in_suspended' => $next ? 'Suspended on the IN device.' : 'IN device opened.',
            default => $next ? 'OUT door closed.' : 'OUT door follows the shift again.',
        };
        if ($failed > 0) {
            $label .= ' '.$failed.' person(s) did not update on the terminal.';
        }

        return response()->json([
            'message' => $label,
            'updated' => $updated,
            'failed' => $failed,
            'rows' => $rows,
        ]);
    }

    public function bulkAssignOptions(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Employee::class);
        abort_unless($request->user()->hasPermission('employees.edit'), 403);

        return response()->json([
            'parent_options' => $this->formattedEmployeeOptions($this->bulkParentOptions($request->user()), $request->user()),
            'child_options' => $this->formattedEmployeeOptions($this->bulkChildOptions($request->user()), $request->user()),
        ]);
    }

    public function bulkAssign(Request $request, HikvisionCredentials $credentials): JsonResponse
    {
        $this->authorize('viewAny', Employee::class);
        abort_unless($request->user()->hasPermission('employees.edit'), 403);

        if ($request->boolean('preview')) {
            $ids = $this->scopedEmployeeListQuery($request, $credentials)
                ->orderBy('employee_code')
                ->limit(2000)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

            return response()->json(['ids' => $ids]);
        }

        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:40'],
            'ids.*' => ['integer'],
            'role_action' => ['required', 'in:keep,set,clear'],
            'role_id' => ['nullable', 'integer', 'exists:roles,id'],
            'parent_action' => ['required', 'in:keep,set,clear'],
            'reporting_manager_id' => ['nullable', 'integer', 'exists:employees,id'],
            'child_ids' => ['sometimes', 'array', 'max:200'],
            'child_ids.*' => ['integer', 'exists:employees,id'],
            'movement_reason' => ['nullable', 'string', 'max:255'],
        ]);

        $ids = array_values(array_unique(array_map('intval', $data['ids'])));
        $result = $this->employees->bulkAssign($request->user(), $ids, $data);

        $filterRoles = $this->filterRoleOptions($request);

        return response()->json([
            'updated' => $result['updated'],
            'assigned' => $result['assigned'],
            'unchanged' => $result['unchanged'],
            'skipped' => $result['skipped'],
            'errors' => $result['errors'],
            'parent_options' => $this->formattedEmployeeOptions($this->bulkParentOptions($request->user()), $request->user()),
            'child_options' => $this->formattedEmployeeOptions($this->bulkChildOptions($request->user()), $request->user()),
            'filter_roles' => $filterRoles->map(fn (Role $r) => ['id' => (int) $r->id, 'name' => $r->name])->values()->all(),
        ]);
    }

    public function toggleSuspended(Request $request, Employee $employee, FaceAccess $faces): JsonResponse|RedirectResponse
    {
        return $this->toggleDoor($request, $employee, $faces, 'in_suspended', true);
    }

    public function toggleOutDoor(Request $request, Employee $employee, FaceAccess $faces): JsonResponse|RedirectResponse
    {
        return $this->toggleDoor($request, $employee, $faces, 'out_door_closed', false);
    }

    private function toggleDoor(Request $request, Employee $employee, FaceAccess $faces, string $field, bool $inDoor): JsonResponse|RedirectResponse
    {
        abort_unless($request->user()->hasPermission('employees.biometrics'), 403);
        $this->authorize('view', $employee);

        if ($employee->is_blocked) {
            $message = 'This person is blocked. Unblock them first.';

            return $request->ajax() || $request->expectsJson()
                ? response()->json(['message' => $message], 422)
                : back()->with('error', $message);
        }

        $previous = (bool) $employee->{$field};
        $previousForced = (bool) $employee->out_door_forced;
        $previousOpened = $employee->in_opened_at;
        $next = $request->boolean($field, ! $previous);
        if ($inDoor) {
            $employee->update([
                $field => $next,
                'in_opened_at' => $next ? null : now(),
            ]);
        } else {
            $employee->update([
                'out_door_forced' => $next,
                'out_door_closed' => $next,
            ]);
            $next ? FaceAccess::clearOutOpen($employee) : FaceAccess::holdOutOpen($employee);
        }

        try {
            $faces->forgetDoorState($employee);
            $fresh = $employee->fresh() ?? $employee;
            $inDoor ? $faces->syncIn($fresh) : $faces->syncNow($fresh, null, 'realtime');
        } catch (\Throwable $exception) {
            $employee->update($inDoor
                ? [$field => $previous, 'in_opened_at' => $previousOpened]
                : ['out_door_forced' => $previousForced, 'out_door_closed' => $previous]);
            if (! $inDoor && ! $next) {
                FaceAccess::clearOutOpen($employee);
            }

            if ($request->ajax() || $request->expectsJson()) {
                return response()->json(['message' => $exception->getMessage() ?: 'The face terminal did not update.'], 422);
            }

            return back()->with('error', $exception->getMessage() ?: 'The face terminal did not update.');
        }

        $employee->refresh();
        $message = match ($field) {
            'in_suspended' => $employee->in_suspended ? 'Suspended on the IN device.' : 'IN device opened.',
            default => $employee->out_door_closed ? 'OUT door closed for this person.' : 'OUT door follows the shift again.',
        };

        if ($request->ajax() || $request->expectsJson()) {
            return response()->json([
                'message' => $message,
                $field => (bool) $employee->{$field},
            ]);
        }

        return back()->with('success', $message);
    }

    public function destroy(Request $request, Employee $employee): RedirectResponse|JsonResponse
    {
        $this->authorize('delete', $employee);

        try {
            $this->remover->delete($employee);
        } catch (ValidationException $exception) {
            $message = collect($exception->errors())->flatten()->first() ?: 'This employee cannot be deleted.';
            if ($request->ajax() || $request->expectsJson()) {
                return response()->json(['message' => $message], 422);
            }

            return back()->with('error', $message);
        } catch (QueryException) {
            $message = 'This employee could not be deleted because related records are still locked.';
            if ($request->ajax() || $request->expectsJson()) {
                return response()->json(['message' => $message], 422);
            }

            return back()->with('error', $message);
        }

        if ($request->ajax() || $request->expectsJson()) {
            return response()->json(['message' => 'Employee deleted. Related attendance, leave, pay, and login data were removed.']);
        }

        return redirect()->route('employees.index')->with('success', 'Employee deleted. Related attendance, leave, pay, and login data were removed.');
    }

    public function export(Request $request): StreamedResponse
    {
        abort_unless($request->user()->hasPermission('employees.import_export'), 403);

        $user = $request->user();
        $includeBank = $user->isSuperAdmin()
            || $user->hasRole('hr-admin')
            || $user->hasPermission('employees.edit')
            || $user->hasPermission('employees.create')
            || $user->hasPermission('bank_accounts.manage');

        return $this->exporter->download($this->employeeListQuery($request), $includeBank);
    }

    public function credentialsExportPreview(Request $request): JsonResponse
    {
        abort_unless($request->user()->hasPermission('employees.import_export'), 403);

        [$query, $department] = $this->credentialsExportScope($request);
        $total = (clone $query)->count();
        $missing = (clone $query)
            ->where(function ($inner): void {
                $inner->whereNull('user_id')
                    ->orWhereNull('generated_password')
                    ->orWhere('generated_password', '');
            })
            ->count();

        return response()->json([
            'total' => $total,
            'with_password' => max(0, $total - $missing),
            'missing_password' => $missing,
            'department_name' => $department?->name,
        ]);
    }

    public function exportCredentials(Request $request, EmployeeLoginService $logins): StreamedResponse|RedirectResponse
    {
        abort_unless($request->user()->hasPermission('employees.import_export'), 403);

        [$query, $department] = $this->credentialsExportScope($request, true);
        if ((clone $query)->count() === 0) {
            return back()->with('error', __('No employees match the selected department and status.'));
        }

        $scopeLabel = $department ? $department->name : 'all-departments';

        return $this->exporter->downloadCredentials(
            $query,
            $scopeLabel,
            $request->user(),
            $request->boolean('auto_generate', true),
            $logins,
        );
    }

    /**
     * @return array{0: \Illuminate\Database\Eloquent\Builder<Employee>, 1: ?Department}
     */
    private function credentialsExportScope(Request $request, bool $strict = false): array
    {
        $user = $request->user();
        $data = $request->validate([
            'scope' => ['nullable', 'in:all,single'],
            'department_id' => ['nullable', 'integer'],
            'status' => ['nullable', 'in:active,all,blocked'],
        ]);

        $scope = $data['scope'] ?? 'all';
        $department = null;
        if ($scope === 'single') {
            $deptId = (int) ($data['department_id'] ?? 0);
            if ($deptId <= 0) {
                if ($strict) {
                    throw ValidationException::withMessages([
                        'department_id' => __('Please select a department.'),
                    ]);
                }

                return [Employee::query()->whereRaw('1 = 0'), null];
            }

            $department = Department::query()->visibleTo($user)->find($deptId);
            if (! $department) {
                throw ValidationException::withMessages([
                    'department_id' => __('Select a department in your scope.'),
                ]);
            }
        }

        $status = $data['status'] ?? 'active';
        if ($status !== 'active' && ! app(AccessScope::class)->seesBlocked($user)) {
            $status = 'active';
        }

        $query = Employee::query()
            ->visibleTo($user)
            ->when($scope === 'single' && $department, fn ($q) => $q->where('department_id', $department->id))
            ->when($status === 'active', fn ($q) => $q->where('is_blocked', false))
            ->when($status === 'blocked', fn ($q) => $q->where('is_blocked', true));

        return [$query, $department];
    }

    public function importForm(): View
    {
        abort_unless(request()->user()->hasPermission('employees.import_export'), 403);

        $user = request()->user();
        $companies = $this->visibleCompanies();
        $activeCompanyId = (int) (app(Workspace::class)->company($user)?->id ?: ($companies->first()->id ?? 0));

        return view('employees.import', [
            'companies' => $companies,
            'activeCompanyId' => $activeCompanyId,
            'departments' => $activeCompanyId > 0
                ? Department::query()->where('company_id', $activeCompanyId)->where('is_active', true)->orderBy('name')->get(['code', 'name'])
                : collect(),
            'types' => $activeCompanyId > 0
                ? EmployeeType::query()->where('company_id', $activeCompanyId)->where('is_active', true)->orderBy('name')->get(['code', 'name'])
                : collect(),
            'statuses' => $activeCompanyId > 0
                ? EmploymentStatus::query()->where('company_id', $activeCompanyId)->where('is_active', true)->orderBy('name')->get(['code', 'name', 'is_exit'])
                : collect(),
            'roles' => Role::query()
                ->where('is_active', true)
                ->when(! $user->isSuperAdmin(), fn ($query) => $query->where('slug', '!=', 'super-admin'))
                ->orderBy('name')
                ->get(['id', 'name', 'slug']),
            'bloodGroups' => $this->importer->allowedBloodGroups($activeCompanyId),
        ]);
    }

    public function import(Request $request): JsonResponse|RedirectResponse
    {
        abort_unless($request->user()->hasPermission('employees.import_export'), 403);

        if ($request->filled('batch_token')) {
            $chunkData = $request->validate([
                'company_id' => ['required', 'integer', 'exists:companies,id'],
                'batch_token' => ['required', 'uuid'],
                'offset' => ['required', 'integer', 'min:0'],
                'limit' => ['sometimes', 'integer', 'min:1', 'max:50'],
            ]);
            $this->guardCompany((int) $chunkData['company_id']);

            $result = $this->importer->commitBatchChunk(
                (string) $chunkData['batch_token'],
                (int) $chunkData['company_id'],
                $request->user(),
                (int) $chunkData['offset'],
                (int) ($chunkData['limit'] ?? 20),
            );

            if ($result['errors'] !== []) {
                return response()->json([
                    'message' => 'Import stopped because a row failed validation.',
                    'errors' => $result['errors'],
                ], 422);
            }

            return response()->json($result);
        }

        $data = $request->validate([
            'company_id' => ['required', 'integer', 'exists:companies,id'],
            'file' => ['required', 'file', 'mimes:xlsx,xls,csv', 'max:10240'],
            'dry_run' => ['sometimes', 'boolean'],
            'prepare' => ['sometimes', 'boolean'],
        ]);
        $this->guardCompany((int) $data['company_id']);

        if ($request->boolean('prepare')) {
            $prepared = $this->importer->prepareBatch($request->file('file'), (int) $data['company_id'], $request->user());
            if ($prepared['errors'] !== []) {
                return response()->json([
                    'message' => 'Some rows need attention before importing.',
                    'errors' => $prepared['errors'],
                    'preview' => $prepared['preview'],
                ], 422);
            }

            $total = $prepared['total'];

            return response()->json([
                'message' => $total.' row'.($total === 1 ? '' : 's').' verified ('.$prepared['created'].' new, '.$prepared['updated'].' update).',
                'batch_token' => $prepared['batch_token'],
                'total' => $total,
                'created' => $prepared['created'],
                'updated' => $prepared['updated'],
                'preview' => $prepared['preview'],
            ]);
        }

        $dryRun = $request->boolean('dry_run');
        $result = $this->importer->import($request->file('file'), (int) $data['company_id'], $request->user(), $dryRun);

        if ($result['errors'] !== []) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'message' => 'Some rows need attention before importing.',
                    'errors' => $result['errors'],
                    'preview' => $result['preview'],
                ], 422);
            }

            return back()->with('error', implode(' ', $result['errors']));
        }

        $total = $result['created'] + $result['updated'];
        $summary = $dryRun
            ? $total.' row'.($total === 1 ? '' : 's').' verified ('.$result['created'].' new, '.$result['updated'].' update).'
            : $total.' employee'.($total === 1 ? '' : 's').' imported ('.$result['created'].' created, '.$result['updated'].' updated).';

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'message' => $summary,
                'dry_run' => $dryRun,
                'created' => $result['created'],
                'updated' => $result['updated'],
                'preview' => $result['preview'],
                'saved' => $result['saved'],
                'redirect_url' => route('employees.index'),
            ]);
        }

        return redirect()->route('employees.index')->with('success', $summary);
    }

    public function template(Request $request)
    {
        abort_unless($request->user()->hasPermission('employees.import_export'), 403);
        $companyId = (int) ($request->input('company_id') ?: app(Workspace::class)->company($request->user())?->id ?: 0);
        if ($companyId > 0) {
            $this->guardCompany($companyId);
        }

        return response()->download(
            $this->importer->template($companyId > 0 ? $companyId : null, (bool) $request->user()?->isSuperAdmin()),
            'employee-import-sample.xlsx'
        );
    }

    public function photo(Employee $employee)
    {
        $this->authorize('view', $employee);
        abort_unless($employee->photograph_path && Storage::disk('local')->exists($employee->photograph_path), 404);

        return Storage::disk('local')->response($employee->photograph_path);
    }

    /**
     * @param  Collection<int, Employee>  $employees
     * @return array<int, array<string, int>>
     */
    private function credentialCounts($employees): array
    {
        if ($employees->isEmpty()) {
            return [];
        }

        $counts = [];
        $rows = EmployeeCredential::query()
            ->whereIn('employee_id', $employees->pluck('id'))
            ->selectRaw('employee_id, kind, COUNT(*) as total')
            ->groupBy('employee_id', 'kind')
            ->get();
        foreach ($rows as $row) {
            $counts[(int) $row->employee_id][(string) $row->kind] = (int) $row->total;
        }

        return $counts;
    }

    /**
     * @return array<string, int>
     */
    private function countsFor(Employee $employee): array
    {
        $counts = ['password' => 0, 'card' => 0, 'finger' => 0, 'face' => 0];
        $rows = EmployeeCredential::query()
            ->where('employee_id', $employee->id)
            ->selectRaw('kind, COUNT(*) as total')
            ->groupBy('kind')
            ->get();
        foreach ($rows as $row) {
            if (array_key_exists((string) $row->kind, $counts)) {
                $counts[(string) $row->kind] = (int) $row->total;
            }
        }

        return $counts;
    }

    /**
     * @return array<string, list<array{id: int, slot: string}>>
     */
    private function slotsFor(Employee $employee): array
    {
        $slots = ['face' => [], 'finger' => []];
        $rows = EmployeeCredential::query()
            ->where('employee_id', $employee->id)
            ->whereIn('kind', ['face', 'finger'])
            ->orderBy('slot')
            ->get(['id', 'kind', 'slot']);
        foreach ($rows as $row) {
            $slots[(string) $row->kind][] = ['id' => (int) $row->id, 'slot' => (string) $row->slot];
        }

        return $slots;
    }

    /**
     * @param  Collection<int, Employee>  $employees
     * @return array<int, array<string, list<array{id: int, slot: string}>>>
     */
    private function credentialSlots($employees): array
    {
        if ($employees->isEmpty()) {
            return [];
        }

        $slots = [];
        $rows = EmployeeCredential::query()
            ->whereIn('employee_id', $employees->pluck('id'))
            ->whereIn('kind', ['face', 'finger'])
            ->orderBy('slot')
            ->get(['id', 'employee_id', 'kind', 'slot']);
        foreach ($rows as $row) {
            $slots[(int) $row->employee_id][(string) $row->kind][] = [
                'id' => (int) $row->id,
                'slot' => (string) $row->slot,
            ];
        }

        return $slots;
    }

    public function sidebarTree(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Employee::class);

        $user = $request->user();
        $canSeeBlocked = ! $this->mobileDirectory($request) && app(AccessScope::class)->seesInactiveInDirectory($user);
        $visible = $this->directoryQuery($request);
        $rows = (clone $visible)
            ->whereNotNull('role_id')
            ->whereNotNull('department_id')
            ->with(['role:id,name,slug,has_parent,has_child,is_active', 'department:id,name,code'])
            ->get(['id', 'role_id', 'department_id', 'is_blocked']);

        $allTotal = (clone $visible)->count();
        $activeTotal = (clone $visible)->where('is_blocked', false)->count();
        $inactiveTotal = $canSeeBlocked ? (clone $visible)->where('is_blocked', true)->count() : 0;

        $groups = [
            'active' => $this->sidebarGroup($rows->where('is_blocked', false), '0', $activeTotal),
            'all' => $this->sidebarGroup($rows, null, $allTotal),
        ];
        if ($canSeeBlocked) {
            $groups['inactive'] = $this->sidebarGroup($rows->where('is_blocked', true), '1', $inactiveTotal);
        }

        return response()->json([
            'can_see_blocked' => $canSeeBlocked,
            'groups' => $groups,
            'departments' => $groups['all']['departments'],
            'total_employees' => $allTotal,
            'all_employees_url' => route('employees.index'),
        ]);
    }

    /**
     * @param  Collection<int, Employee>  $rows
     * @return array{total: int, blocked: ?string, url: string, departments: list<array<string, mixed>>, roles: list<array<string, mixed>>}
     */
    private function sidebarGroup(Collection $rows, ?string $blocked, int $total): array
    {
        $departments = [];
        $roles = [];
        foreach ($rows as $row) {
            $role = $row->role;
            $department = $row->department;
            if (! $role || ! $role->is_active || ! $department) {
                continue;
            }
            $deptId = (int) $department->id;
            $roleId = (int) $role->id;
            if (! isset($departments[$deptId])) {
                $departments[$deptId] = [
                    'department_id' => $deptId,
                    'department_name' => $department->name,
                    'department_code' => $department->code,
                    'total' => 0,
                    'url' => $this->employeeFilterUrl(['blocked' => $blocked, 'department_id' => $deptId]),
                    'roles' => [],
                ];
            }
            $departments[$deptId]['total']++;
            if (! isset($departments[$deptId]['roles'][$roleId])) {
                $departments[$deptId]['roles'][$roleId] = [
                    'role_id' => $roleId,
                    'role_name' => $role->name,
                    'role_slug' => $role->slug,
                    'tier' => $this->roleHierarchyTier($role),
                    'count' => 0,
                    'url' => $this->employeeFilterUrl(['blocked' => $blocked, 'department_id' => $deptId, 'role_id' => $roleId]),
                ];
            }
            $departments[$deptId]['roles'][$roleId]['count']++;

            if (! isset($roles[$roleId])) {
                $roles[$roleId] = [
                    'role_id' => $roleId,
                    'role_name' => $role->name,
                    'role_slug' => $role->slug,
                    'tier' => $this->roleHierarchyTier($role),
                    'count' => 0,
                    'url' => $this->employeeFilterUrl(['blocked' => $blocked, 'role_id' => $roleId]),
                    'departments' => [],
                ];
            }
            $roles[$roleId]['count']++;
            if (! isset($roles[$roleId]['departments'][$deptId])) {
                $roles[$roleId]['departments'][$deptId] = [
                    'department_id' => $deptId,
                    'department_name' => $department->name,
                    'count' => 0,
                    'url' => $this->employeeFilterUrl(['blocked' => $blocked, 'department_id' => $deptId, 'role_id' => $roleId]),
                ];
            }
            $roles[$roleId]['departments'][$deptId]['count']++;
        }

        $departmentList = array_values($departments);
        usort($departmentList, fn (array $a, array $b) => strcasecmp($a['department_name'], $b['department_name']));
        $departmentList = array_map(function (array $entry): array {
            $entry['roles'] = $this->sortedRoleEntries($entry['roles']);

            return $entry;
        }, $departmentList);

        $roleList = $this->sortedRoleEntries($roles);
        $roleList = array_map(function (array $entry): array {
            $departments = array_values($entry['departments']);
            usort($departments, fn (array $a, array $b) => strcasecmp($a['department_name'], $b['department_name']));
            $entry['departments'] = $departments;

            return $entry;
        }, $roleList);

        return [
            'total' => $total,
            'blocked' => $blocked,
            'url' => $this->employeeFilterUrl(['blocked' => $blocked]),
            'departments' => $departmentList,
            'roles' => $roleList,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $roles
     * @return list<array<string, mixed>>
     */
    private function sortedRoleEntries(array $roles): array
    {
        $list = array_values($roles);
        usort($list, fn (array $a, array $b) => ($a['tier'] <=> $b['tier']) ?: strcasecmp($a['role_name'], $b['role_name']));

        return array_map(function (array $roleEntry): array {
            unset($roleEntry['tier']);

            return $roleEntry;
        }, $list);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function employeeFilterUrl(array $query): string
    {
        $clean = [];
        foreach ($query as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $clean[$key] = $value;
        }

        return route('employees.index', $clean);
    }

    public function assignedTeam(Request $request, Employee $employee): JsonResponse
    {
        $this->authorize('view', $employee);

        $visibleIds = $this->directoryQuery($request)->pluck('id');
        $descendantIds = $employee->managedEmployeeIds()->intersect($visibleIds)->values();

        $members = $descendantIds->isEmpty()
            ? collect()
            : Employee::query()
                ->whereIn('id', $descendantIds)
                ->with(['role:id,name,slug,has_parent,has_child', 'department:id,name,code'])
                ->orderBy('first_name')
                ->orderBy('last_name')
                ->orderBy('employee_code')
                ->get(['id', 'reporting_manager_id', 'role_id', 'department_id', 'employee_code', 'first_name', 'middle_name', 'last_name']);

        $byParent = [];
        $memberSet = [];
        foreach ($members as $member) {
            $memberSet[(int) $member->id] = true;
            $parentId = (int) $member->reporting_manager_id;
            $byParent[$parentId][] = $member;
        }

        // Attach any descendants whose intermediate parent was outside viewer's list cleanly under the root.
        $rootParentId = (int) $employee->id;
        foreach ($members as $member) {
            $parentId = (int) $member->reporting_manager_id;
            if ($parentId !== $rootParentId && ! isset($memberSet[$parentId])) {
                $byParent[$rootParentId][] = $member;
            }
        }

        $visited = [$rootParentId => true];
        $buildBranch = function (int $parentId) use (&$buildBranch, &$byParent, &$visited): array {
            $nodes = [];
            foreach ($byParent[$parentId] ?? [] as $child) {
                $childId = (int) $child->id;
                if (isset($visited[$childId])) {
                    continue;
                }
                $visited[$childId] = true;
                $children = $buildBranch($childId);
                $subtreeTotal = count($children);
                foreach ($children as $sub) {
                    $subtreeTotal += (int) $sub['total_count'];
                }
                $nodes[] = [
                    'id' => $childId,
                    'employee_code' => $child->employee_code,
                    'full_name' => $child->full_name,
                    'role_name' => $child->role?->name,
                    'department_name' => $child->department?->name,
                    'url' => route('employees.show', $child),
                    'direct_count' => count($children),
                    'total_count' => $subtreeTotal,
                    'children' => $children,
                ];
            }

            return $nodes;
        };

        $tree = $buildBranch($rootParentId);

        // Role -> department summary strictly for the assigned descendants of this parent.
        $roleGroups = [];
        foreach ($members as $member) {
            $roleName = $member->role?->name ?: __('No Role');
            $roleTier = $member->role ? $this->roleHierarchyTier($member->role) : 99;
            if (! isset($roleGroups[$roleName])) {
                $roleGroups[$roleName] = ['role_name' => $roleName, 'tier' => $roleTier, 'count' => 0, 'departments' => []];
            }
            $roleGroups[$roleName]['count']++;
            $deptName = $member->department?->name ?: __('Unassigned Dept');
            $roleGroups[$roleName]['departments'][$deptName] = ($roleGroups[$roleName]['departments'][$deptName] ?? 0) + 1;
        }
        usort($roleGroups, fn (array $a, array $b) => ($a['tier'] <=> $b['tier']) ?: strcasecmp($a['role_name'], $b['role_name']));
        $roleSummary = array_map(function (array $group): array {
            ksort($group['departments']);
            $depts = [];
            foreach ($group['departments'] as $name => $cnt) {
                $depts[] = ['name' => $name, 'count' => $cnt];
            }
            unset($group['tier']);
            $group['departments'] = $depts;

            return $group;
        }, $roleGroups);

        $employee->loadMissing(['role:id,name', 'department:id,name']);

        return response()->json([
            'parent' => [
                'id' => (int) $employee->id,
                'employee_code' => $employee->employee_code,
                'full_name' => $employee->full_name,
                'role_name' => $employee->role?->name,
                'department_name' => $employee->department?->name,
            ],
            'direct_count' => count($tree),
            'total_count' => $members->count(),
            'role_summary' => $roleSummary,
            'tree' => $tree,
        ]);
    }

    private function filterRoleOptions(Request $request): Collection
    {
        return Role::query()
            ->where('is_active', true)
            ->whereIn('id', $this->directoryQuery($request)->select('role_id'))
            ->orderBy('name')
            ->get(['id', 'name', 'has_parent', 'has_child']);
    }

    /**
     * @param  Collection<int, Employee>  $employees
     * @return list<array{id: int, label: string}>
     */
    private function formattedEmployeeOptions(Collection $employees, \App\Models\User $actor): array
    {
        $multiCompany = Company::query()->visibleTo($actor)->count() > 1;

        return $employees->map(function (Employee $emp) use ($multiCompany): array {
            $label = $emp->full_name.' ('.$emp->employee_code.')'
                .($emp->department ? ' · '.$emp->department->name : '')
                .($emp->role ? ' · '.$emp->role->name : '')
                .($multiCompany && $emp->company ? ' — '.$emp->company->name : '');

            return ['id' => (int) $emp->id, 'label' => $label];
        })->values()->all();
    }

    /**
     * @return Collection<int, Employee>
     */
    private function bulkParentOptions(\App\Models\User $actor): Collection
    {
        $hasCatalog = Employee::query()->visibleTo($actor)->parentCandidates()->exists();

        return Employee::query()
            ->visibleTo($actor)
            ->when($hasCatalog, fn ($query) => $query->parentCandidates())
            ->with(['role:id,name', 'department:id,name', 'company:id,name'])
            ->orderBy('first_name')
            ->orderBy('employee_code')
            ->get(['id', 'company_id', 'department_id', 'first_name', 'middle_name', 'last_name', 'employee_code', 'role_id']);
    }

    /**
     * @return Collection<int, Employee>
     */
    private function bulkChildOptions(\App\Models\User $actor): Collection
    {
        return Employee::query()
            ->visibleTo($actor)
            ->with(['role:id,name', 'department:id,name', 'company:id,name'])
            ->orderBy('first_name')
            ->orderBy('employee_code')
            ->get(['id', 'company_id', 'department_id', 'first_name', 'middle_name', 'last_name', 'employee_code', 'role_id']);
    }

    private function mobileDirectory(Request $request): bool
    {
        return $request->boolean('mobile_list') || $request->header('Sec-CH-UA-Mobile') === '?1'
            || preg_match('/Mobile|iPhone|iPod|Windows Phone/i', (string) $request->userAgent()) === 1;
    }

    private function directoryQuery(Request $request): \Illuminate\Database\Eloquent\Builder
    {
        $access = app(AccessScope::class);
        $mobile = $this->mobileDirectory($request);
        $user = $request->user();
        $query = $access->applyToEmployees(Employee::query(), $user, ! $mobile && $access->seesInactiveInDirectory($user));

        if ($mobile) {
            $query->where('employees.is_blocked', false)
                ->whereDoesntHave('employmentStatus', fn ($q) => $q->where('is_exit', true)->orWhere('is_active', false))
                ->whereDoesntHave('user', fn ($q) => $q->where('is_active', false));
        }

        return $query;
    }

    private function employeeListQuery(Request $request)
    {
        $checklist = trim((string) $request->input('checklist', ''));

        return $this->directoryQuery($request)
            ->when($request->filled('role_id'), fn ($query) => $query->where('role_id', $request->integer('role_id')))
            ->when($request->filled('department_id'), fn ($query) => $query->where('department_id', $request->integer('department_id')))
            ->when(in_array((string) $request->input('blocked'), ['0', '1'], true), fn ($query) => $query->where('is_blocked', $request->input('blocked') === '1'))
            ->when($request->filled('employment_status_id'), fn ($query) => $query->where('employment_status_id', $request->integer('employment_status_id')))
            ->when(in_array($request->input('salary_type'), [Employee::SALARY_HOURS, Employee::SALARY_PIECE], true), fn ($query) => $query->where('employees.salary_type', $request->input('salary_type')))
            ->when($checklist !== '', function ($query) use ($checklist): void {
                match ($checklist) {
                    'pending_any' => $query->where(fn ($inner) => $inner->whereDoesntHave('documents')->orWhereDoesntHave('activeBankAccount')),
                    'both_missing' => $query->whereDoesntHave('documents')->whereDoesntHave('activeBankAccount'),
                    'docs_missing' => $query->whereDoesntHave('documents'),
                    'bank_missing' => $query->whereDoesntHave('activeBankAccount'),
                    'docs_filled' => $query->whereHas('documents'),
                    'bank_filled' => $query->whereHas('activeBankAccount'),
                    'both_filled' => $query->whereHas('documents')->whereHas('activeBankAccount'),
                    default => null,
                };
            })
            ->when($request->filled('q'), fn ($query) => $query->search((string) $request->input('q')));
    }

    /**
     * @return list<string>
     */
    private function employeeRowRelations(bool $withSalary = false): array
    {
        $relations = [
            'department',
            'employmentStatus',
            'workHour',
            'shiftSpans',
            'currentRent',
            'manager:id,first_name,middle_name,last_name,employee_code,is_blocked',
            'role:id,name,has_parent,has_child,is_active',
            'user:id',
            'user.roles:id,name,has_parent,has_child,is_active',
        ];

        if ($withSalary) {
            $relations[] = 'currentSalary';
        }

        return $relations;
    }

    private function roleHierarchyTier(Role $role): int
    {
        if (! $role->has_parent && $role->has_child) {
            return 0;
        }
        if ($role->has_parent && $role->has_child) {
            return 1;
        }
        if ($role->has_parent && ! $role->has_child) {
            return 2;
        }

        return 3;
    }

    /**
     * @param  Collection<int, Employee>  $employees
     * @return array<int, array{direct: int, total: int}>
     */
    private function assignedCounts(\App\Models\User $actor, Collection $employees): array
    {
        if ($employees->isEmpty()) {
            return [];
        }

        $access = app(AccessScope::class);
        $includeInactive = $access->seesInactiveInDirectory($actor);
        $edges = $access->applyToEmployees(Employee::query(), $actor, $includeInactive)
            ->whereNotNull('reporting_manager_id')
            ->get(['id', 'reporting_manager_id']);
        // A hidden blocked person still links the people under them to the line; they are not counted.
        $hidden = [];
        if (! $includeInactive) {
            $blocked = Employee::query()
                ->where('is_blocked', true)
                ->whereNotNull('reporting_manager_id')
                ->get(['id', 'reporting_manager_id']);
            $edges = $edges->concat($blocked);
            $hidden = $blocked->pluck('id')->mapWithKeys(fn ($id) => [(int) $id => true])->all();
        }

        $children = [];
        foreach ($edges as $edge) {
            $children[(int) $edge->reporting_manager_id][] = (int) $edge->id;
        }

        $counts = [];
        foreach ($employees as $employee) {
            $rootId = (int) $employee->id;
            $directIds = $children[$rootId] ?? [];
            $seen = [$rootId => true];
            $queue = [];
            foreach ($directIds as $cid) {
                if (! isset($seen[$cid])) {
                    $seen[$cid] = true;
                    $queue[] = $cid;
                }
            }
            $idx = 0;
            while ($idx < count($queue)) {
                $curr = $queue[$idx++];
                foreach ($children[$curr] ?? [] as $subId) {
                    if (! isset($seen[$subId])) {
                        $seen[$subId] = true;
                        $queue[] = $subId;
                    }
                }
            }
            $shown = fn (int $id): bool => ! isset($hidden[$id]);
            $counts[$rootId] = [
                'direct' => count(array_filter($directIds, $shown)),
                'total' => count(array_filter($queue, $shown)),
            ];
        }

        return $counts;
    }

    /**
     * @return array{0: LengthAwarePaginator, 1: array{total_salary: float, salary_employees: int, avg_salary: float}|null}
     */
    private function filteredEmployees(Request $request, bool $withSalary = false): array
    {
        $this->salaryJoined = false;
        $query = $this->applyDevSalaryListOptions($this->employeeListQuery($request), $request, $withSalary);
        $analytics = ($withSalary && $request->boolean('salary_analytics'))
            ? $this->salaryAnalytics($query)
            : null;

        $employees = $this->applyEmployeeListOrder($query, $request, $withSalary)
            ->with($this->employeeRowRelations(true))
            ->withCount([
                'documents',
                'activeBankAccount as active_bank_accounts_count',
            ])
            ->paginate(PageSize::resolve($request, 12))
            ->onEachSide(1)
            ->appends($request->except(['page', 'partial', 'refresh_devices', 'salary_analytics']));

        return [$employees, $analytics];
    }

    /**
     * @return array{0: LengthAwarePaginator, 1: array<int, array<string, mixed>>, 2: array<int, array<string, int>>, 3: array{total_salary: float, salary_employees: int, avg_salary: float}|null}
     */
    private function filteredEmployeesWithParity(Request $request, HikvisionCredentials $credentials, bool $fresh = false, bool $withSalary = false): array
    {
        $syncFilter = trim((string) $request->input('biometric_sync', ''));
        if (! in_array($syncFilter, ['mismatch', 'synced', 'missing'], true)) {
            [$employees, $analytics] = $this->filteredEmployees($request, $withSalary);
            $counts = $this->credentialCounts($employees->getCollection());
            $parity = $credentials->deviceParity($employees->getCollection(), $counts, $fresh);

            return [$employees, $parity, $counts, $analytics];
        }

        $this->salaryJoined = false;
        $candidates = $this->applyDevSalaryListOptions($this->employeeListQuery($request), $request, $withSalary)
            ->orderBy('employee_code')
            ->limit(2000)
            ->get(['id', 'company_id', 'employee_code']);
        $allCounts = $this->credentialCounts($candidates);
        $allParity = $credentials->deviceParity($candidates, $allCounts, $fresh);
        $matchedIds = $candidates
            ->filter(fn (Employee $row) => ($allParity[$row->id]['status'] ?? null) === $syncFilter)
            ->pluck('id')
            ->all();

        $this->salaryJoined = false;
        $query = $this->applyDevSalaryListOptions($this->employeeListQuery($request), $request, $withSalary)
            ->when($matchedIds === [], fn ($inner) => $inner->whereRaw('1 = 0'), fn ($inner) => $inner->whereIn('id', $matchedIds));
        $analytics = ($withSalary && $request->boolean('salary_analytics'))
            ? $this->salaryAnalytics($query)
            : null;

        $employees = $this->applyEmployeeListOrder($query, $request, $withSalary)
            ->with($this->employeeRowRelations(true))
            ->withCount([
                'documents',
                'activeBankAccount as active_bank_accounts_count',
            ])
            ->paginate(PageSize::resolve($request, 12))
            ->onEachSide(1)
            ->appends($request->except(['page', 'partial', 'refresh_devices', 'salary_analytics']));

        $pageCounts = [];
        $pageParity = [];
        foreach ($employees->getCollection() as $row) {
            if (isset($allCounts[$row->id])) {
                $pageCounts[$row->id] = $allCounts[$row->id];
            }
            if (isset($allParity[$row->id])) {
                $pageParity[$row->id] = $allParity[$row->id];
            }
        }

        return [$employees, $pageParity, $pageCounts, $analytics];
    }

    /**
     * @param  Collection<int, Employee>  $employees
     * @return array<int, true>
     */
    private function visibleParentIds(\App\Models\User $actor, Collection $employees): array
    {
        $managerIds = $employees
            ->pluck('reporting_manager_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($managerIds === []) {
            return [];
        }

        $access = app(AccessScope::class);

        return $access->applyToEmployees(Employee::query(), $actor, $access->seesInactiveInDirectory($actor))
            ->whereIn('id', $managerIds)
            ->pluck('id')
            ->mapWithKeys(fn ($id) => [(int) $id => true])
            ->all();
    }

    private function isManagerEmployeeListView(\App\Models\User $user): bool
    {
        if ($user->isSuperAdmin()
            || $user->hasRole('hr-admin')
            || $user->hasAnyPermission(['employees.edit', 'employees.delete', 'employees.biometrics'])) {
            return false;
        }

        $user->loadMissing('roles', 'employee.role');

        return $user->roles->contains(fn (Role $role) => $role->slug === 'manager')
            || $user->employee?->role?->slug === 'manager';
    }

    /**
     * Latest monthly salary per employee (effective_from <= today), one row each.
     */
    private function latestSalaryAmountsSubquery()
    {
        $today = now()->toDateString();
        $ranked = DB::table('employee_salaries')
            ->selectRaw('employee_id, gross_monthly, ROW_NUMBER() OVER (PARTITION BY employee_id ORDER BY effective_from DESC, id DESC) as rn')
            ->where('effective_from', '<=', $today);

        return DB::query()
            ->fromSub($ranked, 'ranked_salaries')
            ->where('rn', 1)
            ->select('employee_id', 'gross_monthly');
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Builder<\App\Models\Employee>  $query
     * @return \Illuminate\Database\Eloquent\Builder<\App\Models\Employee>
     */
    private function joinLatestSalary($query, bool $inner = false)
    {
        if ($this->salaryJoined) {
            return $query;
        }

        $this->salaryJoined = true;
        $join = $inner ? 'joinSub' : 'leftJoinSub';

        return $query->{$join}($this->latestSalaryAmountsSubquery(), 'cur_sal', 'cur_sal.employee_id', '=', 'employees.id')
            ->select('employees.*');
    }

    /**
     * Dev-mode only: salary range filters via one join (not ofMany whereHas).
     */
    private function applyDevSalaryListOptions($query, Request $request, bool $withSalary)
    {
        if (! $withSalary) {
            return $query;
        }

        $minRaw = $request->input('salary_min');
        $maxRaw = $request->input('salary_max');
        $hasMin = is_numeric($minRaw) && (string) $minRaw !== '';
        $hasMax = is_numeric($maxRaw) && (string) $maxRaw !== '';

        if (! $hasMin && ! $hasMax) {
            return $query;
        }

        $min = $hasMin ? (float) $minRaw : null;
        $max = $hasMax ? (float) $maxRaw : null;
        if ($hasMin && $hasMax && $min > $max) {
            [$min, $max] = [$max, $min];
        }

        $query = $this->joinLatestSalary($query, true)
            ->where('employees.salary_type', Employee::SALARY_HOURS)
            ->where('cur_sal.gross_monthly', '>', 0);

        if ($hasMin) {
            $query->where('cur_sal.gross_monthly', '>=', $min);
        }
        if ($hasMax) {
            $query->where('cur_sal.gross_monthly', '<=', $max);
        }

        return $query;
    }

    /**
     * Default order is employee_code. Dev-mode can sort by joined current monthly salary.
     */
    private function applyEmployeeListOrder($query, Request $request, bool $withSalary)
    {
        $checklist = trim((string) $request->input('checklist', ''));
        $sort = $withSalary ? trim((string) $request->input('salary_sort', '')) : '';
        if (! in_array($sort, ['high', 'low'], true)) {
            if ($checklist === 'pending_any') {
                // Surface employees missing BOTH Docs & Bank first, then missing either.
                $query->orderByRaw(
                    '((CASE WHEN EXISTS (SELECT 1 FROM employee_documents WHERE employee_documents.employee_id = employees.id) THEN 1 ELSE 0 END)'
                    .' + (CASE WHEN EXISTS (SELECT 1 FROM employee_bank_accounts WHERE employee_bank_accounts.employee_id = employees.id AND employee_bank_accounts.is_active = 1) THEN 1 ELSE 0 END)) ASC'
                );
            }

            return $query->orderBy('employees.employee_code');
        }

        $dir = $sort === 'high' ? 'desc' : 'asc';
        $query = $this->joinLatestSalary($query, false);

        return $query
            ->orderByRaw('cur_sal.gross_monthly is null asc')
            ->orderBy('cur_sal.gross_monthly', $dir)
            ->orderBy('employees.employee_code');
    }

    /**
     * Totals for the current filtered set. Only when Analytics is open (salary_analytics=1).
     *
     * @return array{total_salary: float, salary_employees: int, avg_salary: float}
     */
    private function salaryAnalytics($query): array
    {
        $ids = (clone $query)->reorder()->toBase()->select('employees.id')->distinct()->pluck('id');
        if ($ids->isEmpty()) {
            return [
                'total_salary' => 0.0,
                'salary_employees' => 0,
                'avg_salary' => 0.0,
            ];
        }

        $row = DB::query()
            ->fromSub($this->latestSalaryAmountsSubquery(), 'cur_sal')
            ->join('employees as e', 'e.id', '=', 'cur_sal.employee_id')
            ->whereIn('e.id', $ids->all())
            ->where('e.salary_type', Employee::SALARY_HOURS)
            ->where('cur_sal.gross_monthly', '>', 0)
            ->selectRaw('COUNT(*) as salary_employees, COALESCE(SUM(cur_sal.gross_monthly), 0) as total_salary')
            ->first();

        $count = (int) ($row->salary_employees ?? 0);
        $total = round((float) ($row->total_salary ?? 0), 2);

        return [
            'total_salary' => $total,
            'salary_employees' => $count,
            'avg_salary' => $count > 0 ? round($total / $count, 2) : 0.0,
        ];
    }

    private function scopedEmployeeListQuery(Request $request, HikvisionCredentials $credentials)
    {
        $base = $this->employeeListQuery($request);
        $syncFilter = trim((string) $request->input('biometric_sync', ''));
        if (! in_array($syncFilter, ['mismatch', 'synced', 'missing'], true)) {
            return $base;
        }

        $candidates = (clone $base)
            ->orderBy('employee_code')
            ->limit(2000)
            ->get(['id', 'company_id', 'employee_code']);
        $counts = $this->credentialCounts($candidates);
        $parity = $credentials->deviceParity($candidates, $counts);
        $matchedIds = $candidates
            ->filter(fn (Employee $row) => ($parity[$row->id]['status'] ?? null) === $syncFilter)
            ->pluck('id')
            ->all();

        return $matchedIds === [] ? $base->whereRaw('1 = 0') : $base->whereIn('id', $matchedIds);
    }

    /**
     * @return array{weekday_start: string, weekday_end: string, sunday_start?: string, sunday_end?: string, works_sunday: bool}|null
     */
    private function validateTimes(Request $request): ?array
    {
        if (! $request->exists('weekday_start')) {
            return null;
        }

        $works = $request->boolean('works_sunday');
        $rules = [
            'weekday_start' => ['required', 'regex:/^\d{2}:\d{2}(:\d{2})?$/'],
            'weekday_end' => ['required', 'regex:/^\d{2}:\d{2}(:\d{2})?$/'],
        ];
        if ($works) {
            $rules['sunday_start'] = ['required', 'regex:/^\d{2}:\d{2}(:\d{2})?$/'];
            $rules['sunday_end'] = ['required', 'regex:/^\d{2}:\d{2}(:\d{2})?$/'];
        }
        $data = $request->validate($rules, [
            'weekday_start.required' => 'Enter the Monday to Saturday start.',
            'weekday_end.required' => 'Enter the Monday to Saturday end.',
            'sunday_start.required' => 'Enter the Sunday start.',
            'sunday_end.required' => 'Enter the Sunday end.',
        ]);
        $weekStart = $this->hours->clock($data['weekday_start'], '09:00');
        $weekEnd = $this->hours->clock($data['weekday_end'], '18:00');
        if ($this->hours->span($weekStart, $weekEnd) < 30) {
            throw ValidationException::withMessages([
                'weekday_end' => 'Monday to Saturday must cover at least 30 minutes.',
            ]);
        }
        $kind = $request->input('shift_kind');
        $night = $kind === 'night';
        $weekBreak = $this->checkedBreak($request, 'weekday_break_start', 'weekday_break_end', $weekStart, $weekEnd, 'weekday_break_end', 'Monday to Saturday break');
        $sunBreak = ['start' => null, 'end' => null];
        if ($works) {
            $sunStart = $this->hours->clock($data['sunday_start'], '08:00');
            $sunEnd = $this->hours->clock($data['sunday_end'], '13:00');
            if ($this->hours->span($sunStart, $sunEnd) < 30) {
                throw ValidationException::withMessages([
                    'sunday_end' => 'Sunday must cover at least 30 minutes.',
                ]);
            }
            $sunBreak = $this->checkedBreak($request, 'sunday_break_start', 'sunday_break_end', $sunStart, $sunEnd, 'sunday_break_end', $night ? 'Sunday night break' : 'Sunday break');
        }

        return [
            'weekday_start' => $data['weekday_start'],
            'weekday_end' => $data['weekday_end'],
            'sunday_start' => $data['sunday_start'] ?? null,
            'sunday_end' => $data['sunday_end'] ?? null,
            'weekday_break_start' => $weekBreak['start'],
            'weekday_break_end' => $weekBreak['end'],
            'sunday_break_start' => $sunBreak['start'],
            'sunday_break_end' => $sunBreak['end'],
            'works_sunday' => $works,
            'shift_kind' => $night ? 'night' : ($kind === 'day' ? 'day' : null),
        ];
    }

    /**
     * @return array{start: ?string, end: ?string}
     */
    private function checkedBreak(Request $request, string $startKey, string $endKey, string $windowStart, string $windowEnd, string $field, string $label): array
    {
        $pair = $this->hours->pair($request->input($startKey), $request->input($endKey));
        if (($pair['start'] === null) !== ($pair['end'] === null)) {
            throw ValidationException::withMessages([
                $field => 'Enter both the break start and the break end.',
            ]);
        }
        if (! $this->hours->breakFits($windowStart, $windowEnd, $pair['start'], $pair['end'])) {
            throw ValidationException::withMessages([
                $field => $label.' must sit inside the working clock.',
            ]);
        }

        return $pair;
    }

    /**
     * @return array<string, mixed>
     */
    private function formData(?Employee $employee, ?string $returnTo = null): array
    {
        $user = request()->user();
        $returnTo ??= $this->resolveEmployeesReturnUrl(request());
        $employee?->load(['customValues', 'role', 'user.roles', 'activeBankAccount']);
        if ($employee?->activeBankAccount) {
            $employee->activeBankAccount->makeVisible('account_number');
        }
        $canViewDocuments = $employee && \App\Support\PayAccess::canViewDocuments($user, $employee);
        $canAddDocuments = $employee && \App\Support\PayAccess::canAddDocuments($user, $employee);
        $canViewBank = $employee && (\App\Support\PayAccess::canViewBank($user, $employee)
            || \App\Support\PayAccess::canAddBank($user, $employee)
            || \App\Support\PayAccess::canEditBank($user, $employee));
        if ($canViewDocuments || $canAddDocuments) {
            $employee->load('documents');
        }
        if ($canViewBank) {
            $employee->load('bankAccounts');
        }
        $companyId = $employee?->company_id ?? app(Workspace::class)->company($user)?->id;

        $catalog = Employee::query()
            ->visibleTo($user)
            ->when($companyId, fn ($query) => $query->where('company_id', $companyId))
            ->when($employee, fn ($query) => $query->whereKeyNot($employee->id))
            ->with(['role', 'user.roles'])
            ->orderBy('first_name');

        $managers = (clone $catalog)
            ->where(function ($query) use ($employee): void {
                $query->parentCandidates();
                if ($employee?->reporting_manager_id) {
                    $query->orWhere($query->getModel()->getQualifiedKeyName(), $employee->reporting_manager_id);
                }
            })
            ->get();

        $canFullEdit = ! $employee || $user->hasPermission('employees.edit');
        $canEditRent = $employee ? \App\Support\PayAccess::canEditRent($user, $employee) : false;
        $canViewRent = $employee ? \App\Support\PayAccess::canViewRent($user, $employee) : false;
        $showHoursPay = $employee && (
            $user->hasAnyPermission(['salary.view', 'salary.manage', 'employee_rent.view', 'employee_rent.edit'])
            || $canEditRent
            || $canViewRent
            || app(\App\Services\Operations\ShiftSchedule::class)->canAssign($user, $employee)
        );

        return [
            'employee' => $employee,
            'returnTo' => $returnTo,
            'canFullEdit' => $canFullEdit,
            'canEditRent' => $canEditRent,
            'rentOnlyEdit' => (bool) ($employee && ! $canFullEdit && $canEditRent),
            'canEditCredentials' => ! $employee || \App\Support\PayAccess::canEditEmployeeCredentials($user),
            'canViewAccount' => (bool) $canViewBank,
            'canViewDocuments' => (bool) $canViewDocuments,
            'canAddDocuments' => (bool) $canAddDocuments,
            'canDeleteDocuments' => (bool) ($employee && \App\Support\PayAccess::canDeleteDocuments($user, $employee)),
            'needsReportingManager' => (bool) $employee?->needsReportingManager(),
            'departments' => Department::query()->visibleTo($user)->when($companyId, fn ($query) => $query->where('company_id', $companyId))->orderBy('name')->get(),
            'types' => EmployeeType::query()->visibleTo($user)->when($companyId, fn ($query) => $query->where('company_id', $companyId))->orderBy('name')->get(),
            'statuses' => EmploymentStatus::query()->visibleTo($user)->when($companyId, fn ($query) => $query->where('company_id', $companyId))->orderBy('name')->get(),
            'roles' => Role::query()
                ->where(function ($query) use ($employee): void {
                    $query->where('is_active', true);
                    if ($employee?->role_id) {
                        $query->orWhere($query->getModel()->getQualifiedKeyName(), $employee->role_id);
                    }
                })
                ->when(! $user->isSuperAdmin(), fn ($query) => $query->where('slug', '!=', 'super-admin'))
                ->orderBy('name')
                ->get(),
            'managers' => $managers,
            'customFields' => EmployeeCustomField::query()
                ->visibleTo($user)
                ->when($companyId, fn ($query) => $query->where('company_id', $companyId))
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->get(),
            'times' => $employee
                ? $this->hours->editor($employee->loadMissing(['workHour', 'department.workHour']))
                : [
                    'weekday_start' => '09:00',
                    'weekday_end' => '18:00',
                    'sunday_start' => '08:00',
                    'sunday_end' => '13:00',
                    'works_sunday' => true,
                    'shift_kind' => 'day',
                    'day_start' => '09:00',
                    'day_end' => '18:00',
                    'night_start' => '21:00',
                    'night_end' => '06:00',
                    'day_sunday_start' => '08:00',
                    'day_sunday_end' => '13:00',
                    'night_sunday_start' => '21:00',
                    'night_sunday_end' => '02:00',
                    'weekday_break_start' => '',
                    'weekday_break_end' => '',
                    'sunday_break_start' => '',
                    'sunday_break_end' => '',
                    'day_break_start' => '',
                    'day_break_end' => '',
                    'night_break_start' => '',
                    'night_break_end' => '',
                    'day_sunday_break_start' => '',
                    'day_sunday_break_end' => '',
                    'night_sunday_break_start' => '',
                    'night_sunday_break_end' => '',
                    'night_works_sunday' => false,
                    'department_name' => 'this department',
                    'department_night_sunday_start' => '21:00',
                    'department_night_sunday_end' => '02:00',
                    'department_night_sunday_break_start' => '',
                    'department_night_sunday_break_end' => '',
                ],
            'terminals' => $employee
                ? Device::query()
                    ->where('company_id', $employee->company_id)
                    ->where(function ($query) use ($employee): void {
                        $query->whereHas('users', fn ($users) => $users->where('employee_id', $employee->id))
                            ->orWhereHas('terminalUsers', fn ($people) => $people->where('employee_id', $employee->id));
                    })
                    ->orderBy('name')
                    ->get()
                : collect(),
            'hoursPayDetail' => $showHoursPay
                ? app(\App\Http\Controllers\Operations\HoursPayController::class)->detailFor(
                    request(),
                    $employee->loadMissing(['department.workHour', 'workHour'])
                )
                : null,
        ];
    }

    private function listReturnSessionKey(): string
    {
        return 'employees.list_return_url';
    }

    private function employeesIndexPath(): string
    {
        return '/'.ltrim((string) (parse_url(route('employees.index'), PHP_URL_PATH) ?: 'employees'), '/');
    }

    /**
     * Only internal /employees list URLs may be stored or redirected to.
     */
    private function sanitizeEmployeesReturnUrl(mixed $raw, Request $request): ?string
    {
        if (! is_string($raw)) {
            return null;
        }

        $candidate = trim($raw);
        if ($candidate === '' || strlen($candidate) > 2000 || preg_match('/[\r\n\0\\\\]/', $candidate)) {
            return null;
        }

        $parsed = parse_url($candidate);
        if ($parsed === false) {
            return null;
        }

        if (isset($parsed['user']) || isset($parsed['pass'])) {
            return null;
        }

        if (isset($parsed['scheme']) || isset($parsed['host'])) {
            $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
            $host = strtolower((string) ($parsed['host'] ?? ''));
            if (! in_array($scheme, ['http', 'https'], true) || $host !== strtolower($request->getHost())) {
                return null;
            }
            if (isset($parsed['port']) && (int) $parsed['port'] !== (int) $request->getPort()) {
                return null;
            }
        } elseif (! str_starts_with($candidate, '/') || str_starts_with($candidate, '//')) {
            return null;
        }

        $indexPath = $this->employeesIndexPath();
        $path = '/'.ltrim((string) ($parsed['path'] ?? ''), '/');
        if ($path !== $indexPath) {
            return null;
        }

        $query = [];
        if (isset($parsed['query']) && $parsed['query'] !== '') {
            parse_str($parsed['query'], $query);
        }

        return $this->formatEmployeesReturnUrl($indexPath, $query);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function formatEmployeesReturnUrl(string $indexPath, array $query): string
    {
        $ignored = ['partial', 'refresh_devices', 'salary_analytics', 'devmode', 'append', '_', 'return_to'];
        $clean = [];

        foreach ($query as $key => $value) {
            if (! is_string($key) || in_array($key, $ignored, true) || is_array($value)) {
                continue;
            }
            $str = is_scalar($value) ? (string) $value : '';
            if ($str !== '') {
                $clean[$key] = $str;
            }
        }

        $encoded = http_build_query($clean);

        return $encoded !== '' ? $indexPath.'?'.$encoded : $indexPath;
    }

    private function storeEmployeesReturnUrl(Request $request): string
    {
        $url = $this->formatEmployeesReturnUrl($this->employeesIndexPath(), $request->query());

        if (! $request->boolean('append')) {
            $request->session()->put($this->listReturnSessionKey(), $url);
        }

        return $url;
    }

    private function resolveEmployeesReturnUrl(Request $request, mixed $candidate = null): string
    {
        $explicit = $this->sanitizeEmployeesReturnUrl($candidate, $request);
        if ($explicit !== null) {
            return $explicit;
        }

        $fromQuery = $this->sanitizeEmployeesReturnUrl($request->query('return_to'), $request);
        if ($fromQuery !== null) {
            return $fromQuery;
        }

        $fromReferer = $this->sanitizeEmployeesReturnUrl($request->headers->get('referer'), $request);
        if ($fromReferer !== null) {
            return $fromReferer;
        }

        $fromSession = $this->sanitizeEmployeesReturnUrl($request->session()->get($this->listReturnSessionKey()), $request);
        if ($fromSession !== null) {
            return $fromSession;
        }

        return $this->employeesIndexPath();
    }
}
