<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Operations\Concerns\UsesWorkspace;
use App\Models\AttendanceDay;
use App\Models\AttendancePunch;
use App\Models\AttendanceRule;
use App\Models\AttendanceSession;
use App\Models\CompanySetting;
use App\Models\Employee;
use App\Models\GatePass;
use App\Services\Devices\DeviceSync;
use App\Services\Devices\HikvisionAttendance;
use App\Services\Operations\AttendanceCalculator;
use Carbon\Carbon;
use App\Services\Devices\OutLockPause;
use App\Services\Employees\EmployeeLoginService;
use App\Services\Employees\InactivePunchBlocker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class SettingController extends Controller
{
    use UsesWorkspace;

    public function edit(Request $request, InactivePunchBlocker $blocker, OutLockPause $outLock): View
    {
        abort_unless($request->user()->hasPermission('settings.manage'), 403);

        $setting = CompanySetting::forCompany($this->companyId());
        $people = $blocker->candidates($setting);
        $term = trim((string) $request->query('overdue', ''));
        $tokens = preg_split('/\s+/u', mb_strtolower($term), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $matched = $tokens === []
            ? $people
            : $people->filter(function ($person) use ($tokens): bool {
                $haystack = mb_strtolower($person->full_name.' '.$person->employee_code.' '.($person->email ?? ''));
                foreach ($tokens as $token) {
                    if (! str_contains($haystack, $token)) {
                        return false;
                    }
                }

                return true;
            })->values();

        $perPage = \App\Support\PageSize::resolve($request, 12);
        $page = max(1, (int) $request->query('page', 1));
        $idle = new LengthAwarePaginator(
            $matched->forPage($page, $perPage)->values(),
            $matched->count(),
            $perPage,
            $page,
            ['path' => route('settings.edit'), 'pageName' => 'page'],
        );
        $idle->appends($request->except('page', 'partial'))->onEachSide(1);

        $missingPasswordsCount = $this->missingPasswordsQuery($this->companyId())->count();

        $envPublicIp = CompanySetting::cleanPublicCandidate((string) (config('hikvision.public_host') ?: config('hikvision.host')));
        $oldIps = old('hikvision_public_ips');
        $publicIps = is_array($oldIps)
            ? array_values(array_map('strval', $oldIps))
            : $setting->publicIps();

        $data = [
            'setting' => $setting,
            'attendanceRule' => AttendanceRule::forCompany($this->companyId()),
            'company' => \App\Models\Company::query()->find($this->companyId()),
            'idle' => $idle,
            'blocker' => $blocker,
            'overdueTotal' => $people->count(),
            'overdueTerm' => $term,
            'missingPasswordsCount' => $missingPasswordsCount,
            'publicIps' => $publicIps,
            'envPublicIp' => $envPublicIp,
            'activePublicIp' => (string) Cache::get('hikvision.active_public_ip', ''),
            'canManageOutLock' => $request->user()->isSuperAdmin(),
            'outLockEnforced' => $request->user()->isSuperAdmin()
                ? $outLock->enforcedPeople($this->companyId(), $request->user())
                : collect(),
        ];

        if ($request->boolean('partial')) {
            return view('admin.settings._idle', $data);
        }

        return view('admin.settings.index', $data);
    }

    /** Company name and logo. The header, the browser tab, the sign-in card, and the installed app follow them. */
    private function saveBrand(Request $request): void
    {
        $data = $request->validate([
            'company_name' => ['sometimes', 'required', 'string', 'max:120'],
            'company_logo' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048'],
            'remove_logo' => ['sometimes', 'boolean'],
        ]);
        $company = \App\Models\Company::query()->find($this->companyId());
        if (! $company) {
            return;
        }

        if (isset($data['company_name'])) {
            $company->name = trim($data['company_name']);
        }
        if ($request->hasFile('company_logo')) {
            $old = (string) $company->logo_path;
            $company->logo_path = $request->file('company_logo')->store('company-logos', 'local');
            if ($old !== '') {
                \Illuminate\Support\Facades\Storage::disk('local')->delete($old);
            }
        } elseif ($request->boolean('remove_logo') && $company->logo_path) {
            \Illuminate\Support\Facades\Storage::disk('local')->delete($company->logo_path);
            $company->logo_path = null;
        }
        $company->save();
        \App\Support\Brand::forget();
    }

    public function update(Request $request, InactivePunchBlocker $blocker): RedirectResponse|JsonResponse
    {
        abort_unless($request->user()->hasPermission('settings.manage'), 403);

        if ($request->filled('door_ids')) {
            $ids = $request->validate([
                'door_ids' => ['required', 'array', 'max:20'],
                'door_ids.*' => ['integer'],
            ])['door_ids'];
            $companyIds = Employee::query()
                ->where('company_id', $this->companyId())
                ->whereIn('id', $ids)
                ->pluck('id')
                ->all();
            app(\App\Services\GatePass\OutDoorAuthorizationService::class)->syncEmployees($companyIds, true);

            return response()->json([
                'written' => count($companyIds),
                'message' => __('OUT doors updated.'),
            ]);
        }

        // Older clients submit the complete form. Each settings panel submits only its own values.
        $section = $request->validate(['section' => ['sometimes', 'in:company,inactive,holidays,out,network']])['section'] ?? null;
        $saveInactive = $section === null || $section === 'inactive';
        $saveOut = $section === null || $section === 'out';
        $saveHolidays = $section === null || $section === 'holidays';
        $saveNetwork = $section === null || $section === 'network';

        $data = $request->validate([
            'block_inactive_enabled' => ['sometimes', 'boolean'],
            'block_inactive_days' => [$saveInactive ? 'required' : 'sometimes', 'integer', 'min:1', 'max:365'],
            'out_inactive_minutes' => [$saveOut ? 'required' : 'sometimes', 'integer', 'min:0', 'max:240'],
            'holiday_sandwich_enabled' => ['sometimes', 'boolean'],
            'holiday_day_start' => [$section === 'holidays' ? 'required' : 'sometimes', 'date_format:H:i,H:i:s'],
            'holiday_day_end' => [$section === 'holidays' ? 'required' : 'sometimes', 'date_format:H:i,H:i:s'],
            'holiday_night_start' => [$section === 'holidays' ? 'required' : 'sometimes', 'date_format:H:i,H:i:s'],
            'holiday_night_end' => [$section === 'holidays' ? 'required' : 'sometimes', 'date_format:H:i,H:i:s'],
            'hikvision_public_ips' => ['nullable', 'array', 'max:20'],
            'hikvision_public_ips.*' => ['nullable', 'string', 'max:64'],
        ]);

        $setting = CompanySetting::forCompany($this->companyId());
        $publicIps = $saveNetwork ? $this->validatedPublicIps(
            $request->has('hikvision_public_ips') || $request->boolean('hikvision_public_ips_present')
                ? (array) ($data['hikvision_public_ips'] ?? [])
                : $setting->publicIps()
        ) : null;

        if ($section === null || $section === 'company') {
            $this->saveBrand($request);
        }

        $minutesChanged = $saveOut && (int) $setting->out_inactive_minutes !== (int) $data['out_inactive_minutes'];

        $changes = [];
        if ($saveInactive) {
            $changes = [
                'block_inactive_enabled' => $request->boolean('block_inactive_enabled'),
                'block_inactive_days' => (int) $data['block_inactive_days'],
            ];
        }
        if ($saveOut) {
            $changes['out_inactive_minutes'] = (int) $data['out_inactive_minutes'];
        }
        if ($saveNetwork) {
            $changes['hikvision_public_ips'] = $publicIps;
        }
        if ($saveHolidays) {
            foreach (['holiday_day_start', 'holiday_day_end', 'holiday_night_start', 'holiday_night_end'] as $field) {
                if (isset($data[$field])) {
                    $changes[$field] = substr($data[$field], 0, 5).':00';
                }
            }
        }
        if ($changes) {
            $setting->update($changes);
        }

        if ($saveHolidays && $request->boolean('holiday_sandwich_present')) {
            $rule = AttendanceRule::forCompany($setting->company_id);
            $rule->update([
                'holiday_sandwich_enabled' => $request->boolean('holiday_sandwich_enabled'),
            ]);
        }

        $doorIds = [];
        if ($minutesChanged) {
            $doors = app(\App\Services\GatePass\OutDoorAuthorizationService::class);
            $doorIds = $doors->pauseAffectedIds((int) $setting->company_id);
            if (! $request->expectsJson() && ! $request->ajax()) {
                $doors->syncEmployees($doorIds, true);
            }
        }

        $blocked = $saveInactive && $setting->block_inactive_enabled
            ? $blocker->apply($setting->company_id)
            : 0;

        $message = $setting->block_inactive_enabled
            ? ($blocked ? "Settings saved. {$blocked} employee(s) suspended on the IN device." : 'Settings saved. No employees needed suspending.')
            : 'Settings saved. Auto-suspend is off.';

        if (! $saveInactive) {
            $message = __('Settings saved.');
        }

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'message' => $message,
                'door_ids' => $doorIds,
                'company_name' => \App\Models\Company::query()->find($this->companyId())?->name,
                'logo_url' => \App\Support\Brand::logoUrl(),
            ]);
        }

        return redirect()->route('settings.edit')->with('success', $message);
    }

    public function searchOutLockEmployees(Request $request, OutLockPause $outLock): JsonResponse
    {
        abort_unless($request->user()->isSuperAdmin(), 403);

        return response()->json([
            'results' => $outLock->search($this->companyId(), $request->user(), (string) $request->query('q', '')),
        ]);
    }

    public function updateOutLock(Request $request, OutLockPause $outLock): JsonResponse
    {
        abort_unless($request->user()->isSuperAdmin(), 403);

        if ($request->filled('ids')) {
            $ids = $request->validate([
                'ids' => ['required', 'array', 'max:20'],
                'ids.*' => ['integer'],
            ])['ids'];
            $companyIds = Employee::query()
                ->where('company_id', $this->companyId())
                ->whereIn('id', $ids)
                ->pluck('id')
                ->all();
            app(\App\Services\GatePass\OutDoorAuthorizationService::class)->syncEmployees($companyIds, true);

            return response()->json($outLock->state($this->companyId(), $request->user(), __('OUT doors updated.'), $companyIds) + [
                'written' => count($companyIds),
            ]);
        }

        $data = $request->validate([
            'paused' => ['required', 'boolean'],
            'scope' => ['required', 'in:all,one'],
            'employee_id' => ['nullable', 'integer'],
            'defer' => ['sometimes', 'boolean'],
        ]);

        $defer = $request->boolean('defer') && ($data['scope'] ?? '') === 'all';
        $state = $outLock->apply(
            $this->companyId(),
            $request->user(),
            $request->boolean('paused'),
            (string) $data['scope'],
            isset($data['employee_id']) ? (int) $data['employee_id'] : null,
            ! $defer,
        );

        return response()->json($state);
    }

    public function generateMissingPasswords(Request $request, EmployeeLoginService $logins): JsonResponse|RedirectResponse
    {
        abort_unless($request->user()->hasPermission('settings.manage'), 403);

        $companyId = $this->companyId();
        $targets = $this->missingPasswordsQuery($companyId)
            ->orderBy('id')
            ->get();

        $generated = 0;
        foreach ($targets as $employee) {
            if ($employee->user_id !== null && filled($employee->generated_password)) {
                continue;
            }
            $logins->ensure($employee, false, $request->user());
            $generated++;
        }

        $remaining = $this->missingPasswordsQuery($companyId)->count();
        $message = $generated > 0
            ? trans_choice('{1} Generated login & password for :count employee.|[2,*] Generated logins & passwords for :count employees.', $generated, ['count' => $generated])
            : __('All employees already have a generated password.');

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'generated' => $generated,
                'remaining' => $remaining,
                'message' => $message,
            ]);
        }

        return redirect()->route('settings.edit')->with('success', $message);
    }

    /**
     * Build the IN-date sessions for one date from saved punches, check existing day/pass rows,
     * update each session to use its last OUT punch, and recalculate worked time & status.
     */
    public function rebuildSessions(Request $request, DeviceSync $sync, AttendanceCalculator $calculator): JsonResponse
    {
        abort_unless($request->user()->hasPermission('settings.manage'), 403);

        $data = $request->validate([
            'date' => ['required', 'date'],
            'fill_missing' => ['sometimes', 'boolean'],
        ]);
        $date = Carbon::parse($data['date'], 'Asia/Kolkata')->startOfDay();
        abort_if($date->isFuture(), 422, 'Pick a date that is not in the future.');
        set_time_limit(120);

        $companyId = $this->companyId();
        $workDate = $date->toDateString();

        $before = AttendanceDay::query()
            ->whereDate('work_date', $workDate)
            ->whereIn('employee_id', Employee::query()->where('company_id', $companyId)->select('id'))
            ->get(['employee_id', 'punch_in', 'punch_out', 'minutes_worked', 'status'])
            ->keyBy('employee_id');

        $punchIds = AttendancePunch::query()
            ->where('punched_at', '>=', $date)
            ->where('punched_at', '<', $date->copy()->addDay())
            ->distinct()
            ->pluck('employee_id');
        $dayIds = AttendanceDay::query()
            ->whereDate('work_date', $workDate)
            ->distinct()
            ->pluck('employee_id');
        $sessionIds = AttendanceSession::query()
            ->whereDate('work_date', $workDate)
            ->distinct()
            ->pluck('employee_id');
        $passIds = GatePass::query()
            ->whereDate('date', $workDate)
            ->whereIn('status', [GatePass::STATUS_APPROVED, GatePass::STATUS_EXPIRED])
            ->distinct()
            ->pluck('employee_id');

        $ids = $punchIds->merge($dayIds)->merge($sessionIds)->merge($passIds)->unique()->values();

        $done = 0;
        if ($ids->isNotEmpty()) {
            Employee::query()
                ->where('company_id', $companyId)
                ->whereIn('id', $ids)
                ->orderBy('id')
                ->each(function (Employee $employee) use ($sync, $date, &$done): void {
                    $sync->rebuildDay($employee, $date);
                    $done++;
                });
        }

        $filled = 0;
        if ($request->boolean('fill_missing')) {
            $haveIds = AttendanceDay::query()
                ->whereDate('work_date', $workDate)
                ->whereIn('employee_id', Employee::query()->where('company_id', $companyId)->select('id'))
                ->pluck('employee_id');

            $this->activeEmployees()
                ->whereNotIn('id', $haveIds)
                ->where(function ($query) use ($workDate): void {
                    $query->whereNull('joining_date')
                        ->orWhereDate('joining_date', '<=', $workDate);
                })
                ->orderBy('id')
                ->each(function (Employee $employee) use ($calculator, $date, &$filled): void {
                    $calculator->recalculate($employee, $date, false);
                    $filled++;
                });
        }

        Cache::forget('devices.reapply-stamp');

        $after = AttendanceDay::query()
            ->whereDate('work_date', $workDate)
            ->whereIn('employee_id', Employee::query()->where('company_id', $companyId)->select('id'))
            ->get(['employee_id', 'punch_in', 'punch_out', 'minutes_worked', 'status']);

        $fixed = 0;
        foreach ($after as $row) {
            $prev = $before->get($row->employee_id);
            if (! $prev) {
                continue;
            }
            if ((string) $prev->punch_in !== (string) $row->punch_in
                || (string) $prev->punch_out !== (string) $row->punch_out
                || (int) $prev->minutes_worked !== (int) $row->minutes_worked
                || (string) $prev->status !== (string) $row->status) {
                $fixed++;
            }
        }

        $sessions = AttendanceSession::query()
            ->whereDate('work_date', $workDate)
            ->whereIn('employee_id', Employee::query()->where('company_id', $companyId)->select('id'))
            ->count();

        return response()->json([
            'date' => $workDate,
            'employees' => $done,
            'filled' => $filled,
            'fixed' => $fixed,
            'sessions' => $sessions,
            'worked_minutes' => (int) $after->sum('minutes_worked'),
        ]);
    }

    /**
     * Pull one date from IN and OUT machines and store scans that are missing in HRMS.
     * Existing punches stay. The minute-pull cursor is not moved.
     */
    public function syncMissingPunches(Request $request, HikvisionAttendance $attendance): JsonResponse
    {
        abort_unless($request->user()->hasPermission('settings.manage'), 403);

        $data = $request->validate(['date' => ['required', 'date']]);
        $date = Carbon::parse($data['date'], 'Asia/Kolkata')->startOfDay();
        abort_if($date->isFuture(), 422, 'Pick a date that is not in the future.');
        set_time_limit(120);

        try {
            $result = $attendance->pullDay($date);
        } catch (\RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        if (($result['succeeded'] ?? 0) === 0 && $result['failed'] !== []) {
            return response()->json([
                'message' => $this->missingPunchErrorMessage($result['failed'], $result['errors'] ?? []),
                'failed' => $result['failed'],
                'errors' => $result['errors'] ?? [],
            ], 422);
        }

        return response()->json([
            'date' => $date->toDateString(),
            'scanned' => $result['scanned'],
            'stored' => $result['stored'],
            'held' => $result['held'],
            'rebuilt' => $result['rebuilt'],
            'truncated' => $result['truncated'],
            'failed' => $result['failed'],
            'errors' => $result['errors'] ?? [],
        ]);
    }

    /**
     * @param  array<int, mixed>  $rawIps
     * @return list<string>
     */
    private function validatedPublicIps(array $rawIps): array
    {
        $clean = [];
        $seen = [];
        foreach (array_values($rawIps) as $index => $raw) {
            $value = trim((string) $raw);
            if ($value === '') {
                continue;
            }
            $stripped = trim((string) preg_replace('#^https?://#i', '', $value));
            $stripped = explode('/', $stripped)[0];
            if (str_contains($stripped, ':')) {
                $stripped = explode(':', $stripped)[0];
            }
            if (! filter_var($stripped, FILTER_VALIDATE_IP)) {
                throw ValidationException::withMessages([
                    'hikvision_public_ips.'.$index => 'Enter a valid public IP address (got '.$value.').',
                ]);
            }
            if (filter_var($stripped, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                throw ValidationException::withMessages([
                    'hikvision_public_ips.'.$index => 'Use an office public WAN IP instead of a local IP ('.$stripped.').',
                ]);
            }
            if (! isset($seen[$stripped])) {
                $seen[$stripped] = true;
                $clean[] = $stripped;
            }
        }

        return $clean;
    }

    /**
     * @param  list<string>  $failed
     * @param  array<string, array{host: string, auth: bool, message: string}>  $errors
     */
    private function missingPunchErrorMessage(array $failed, array $errors): string
    {
        $parts = [];
        $onlyAuth = true;
        $hasPublic = CompanySetting::configuredPublicIps($this->companyId()) !== [];
        foreach ($failed as $registerId) {
            $info = $errors[$registerId] ?? null;
            if (! is_array($info)) {
                $onlyAuth = false;
                $parts[] = $registerId;
                continue;
            }
            if (! ($info['auth'] ?? false)) {
                $onlyAuth = false;
            }
            $host = trim((string) ($info['host'] ?? ''));
            $detail = trim((string) ($info['message'] ?? ''));
            $label = $host !== '' ? $registerId.' ('.$host.')' : $registerId;
            $line = $detail !== '' ? $label.': '.$detail : $label;
            $hostOnly = explode(':', $host)[0];
            if (! ($info['auth'] ?? false) && $hasPublic && $hostOnly !== '' && filter_var($hostOnly, FILTER_VALIDATE_IP) && filter_var($hostOnly, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                $line .= ' [private LAN IP — set its forwarded port in Devices to reach remotely]';
            }
            $parts[] = $line;
        }

        if ($onlyAuth) {
            return 'Could not log into the terminals: '.implode('; ', $parts).'. Check the device username and password.';
        }

        return 'Could not read the terminals: '.implode('; ', $parts);
    }

    private function missingPasswordsQuery(int $companyId)
    {
        return Employee::query()
            ->where('company_id', $companyId)
            ->where(function ($query): void {
                $query->whereNull('user_id')
                    ->orWhereNull('generated_password')
                    ->orWhere('generated_password', '');
            });
    }
}
