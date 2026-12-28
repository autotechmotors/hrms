<?php

namespace App\Http\Controllers\Organization;

use App\Http\Controllers\Concerns\GuardsCompany;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Operations\Concerns\UsesWorkspace;
use App\Models\CompanySetting;
use App\Models\Department;
use App\Models\DepartmentAssignmentRule;
use App\Services\Employees\DepartmentAssignmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class DepartmentSettingsController extends Controller
{
    use GuardsCompany, UsesWorkspace;

    public function __construct(
        private readonly DepartmentAssignmentService $assignments,
    ) {}

    public function index(Request $request): View
    {
        abort_unless($request->user()->hasAnyPermission(['departments.view', 'departments.settings']), 403);

        $companyId = $this->companyId();
        $this->guardCompany($companyId);

        $setting = CompanySetting::forCompany($companyId)->load('defaultDepartment');
        $departments = Department::query()
            ->where('company_id', $companyId)
            ->withCount(['employees', 'assignmentRules'])
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get();

        $rules = DepartmentAssignmentRule::query()
            ->where('company_id', $companyId)
            ->with('department:id,name,code,is_active')
            ->orderBy('priority')
            ->orderBy('prefix')
            ->orderBy('code_pattern')
            ->get();

        $preview = $this->assignments->previewSync($companyId);

        return view('organization.departments.settings', [
            'setting' => $setting,
            'departments' => $departments,
            'rules' => $rules,
            'preview' => $preview,
            'canEdit' => $request->user()->hasPermission('departments.edit'),
            'canCreate' => $request->user()->hasPermission('departments.create'),
        ]);
    }

    public function updateSettings(Request $request): JsonResponse|RedirectResponse
    {
        $this->authorizeEdit($request);
        $companyId = $this->companyId();
        $this->guardCompany($companyId);

        $data = $request->validate([
            'default_department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'auto_assign_department_on_create' => ['sometimes', 'boolean'],
            'auto_assign_department_on_code_update' => ['sometimes', 'boolean'],
        ]);

        if (! empty($data['default_department_id'])) {
            $deptExists = Department::query()
                ->where('company_id', $companyId)
                ->whereKey((int) $data['default_department_id'])
                ->exists();
            if (! $deptExists) {
                throw ValidationException::withMessages([
                    'default_department_id' => __('Select a default department belonging to this company.'),
                ]);
            }
        }

        $setting = CompanySetting::forCompany($companyId);
        $setting->forceFill([
            'default_department_id' => ! empty($data['default_department_id']) ? (int) $data['default_department_id'] : null,
            'auto_assign_department_on_create' => $request->boolean('auto_assign_department_on_create'),
            'auto_assign_department_on_code_update' => $request->boolean('auto_assign_department_on_code_update'),
        ])->save();

        $message = __('Department auto-assignment settings saved.');
        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'message' => $message,
                'setting' => $setting->fresh('defaultDepartment'),
            ]);
        }

        return back()->with('success', $message);
    }

    public function storeDepartment(Request $request): JsonResponse|RedirectResponse
    {
        $this->authorize('create', Department::class);
        $companyId = $this->companyId();
        $this->guardCompany($companyId);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'code' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/'],
            'description' => ['nullable', 'string', 'max:500'],
            'is_active' => ['sometimes', 'boolean'],
            'rule_prefix' => ['nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9_-]*$/'],
            'rule_pattern' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]*$/'],
        ]);

        $this->assertUniqueDepartment($companyId, $data['name'], $data['code']);

        $department = Department::query()->create([
            'company_id' => $companyId,
            'name' => trim((string) $data['name']),
            'code' => strtoupper(trim((string) $data['code'])),
            'description' => filled($data['description'] ?? null) ? trim((string) $data['description']) : null,
            'is_active' => $request->has('is_active') ? $request->boolean('is_active') : true,
        ]);

        $rulePattern = $this->assignments->normalizeSegment($data['rule_pattern'] ?? '');
        if ($rulePattern !== '') {
            $rulePrefix = $this->assignments->normalizeSegment($data['rule_prefix'] ?? '');
            DepartmentAssignmentRule::query()->firstOrCreate(
                [
                    'company_id' => $companyId,
                    'prefix' => $rulePrefix,
                    'code_pattern' => $rulePattern,
                ],
                [
                    'department_id' => $department->id,
                    'priority' => 50,
                    'is_active' => true,
                ],
            );
        }

        $message = __('Department ":name" created.', ['name' => $department->name]);
        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'message' => $message,
                'department' => $department->loadCount(['employees', 'assignmentRules']),
            ], 201);
        }

        return back()->with('success', $message);
    }

    public function updateDepartment(Request $request, Department $department): JsonResponse|RedirectResponse
    {
        $this->authorize('update', $department);
        $this->guardCompany((int) $department->company_id);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'code' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/'],
            'description' => ['nullable', 'string', 'max:500'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $this->assertUniqueDepartment((int) $department->company_id, $data['name'], $data['code'], (int) $department->id);

        $department->update([
            'name' => trim((string) $data['name']),
            'code' => strtoupper(trim((string) $data['code'])),
            'description' => filled($data['description'] ?? null) ? trim((string) $data['description']) : null,
            'is_active' => $request->has('is_active') ? $request->boolean('is_active') : $department->is_active,
        ]);

        $message = __('Department ":name" updated.', ['name' => $department->name]);
        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'message' => $message,
                'department' => $department->fresh()->loadCount(['employees', 'assignmentRules']),
            ]);
        }

        return back()->with('success', $message);
    }

    public function toggleDepartment(Request $request, Department $department): JsonResponse|RedirectResponse
    {
        $this->authorize('update', $department);
        $this->guardCompany((int) $department->company_id);

        $department->forceFill(['is_active' => ! $department->is_active])->save();

        $message = $department->is_active
            ? __('Department ":name" activated.', ['name' => $department->name])
            : __('Department ":name" deactivated.', ['name' => $department->name]);

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'message' => $message,
                'department' => $department->fresh(),
            ]);
        }

        return back()->with('success', $message);
    }

    public function storeRule(Request $request): JsonResponse|RedirectResponse
    {
        $this->authorizeEdit($request);
        $companyId = $this->companyId();
        $this->guardCompany($companyId);

        $validated = $this->validateRulePayload($request, $companyId);
        $rule = DepartmentAssignmentRule::query()->create([
            'company_id' => $companyId,
            ...$validated,
        ]);

        $message = __('Mapping rule ":pattern" added.', ['pattern' => $rule->patternLabel()]);
        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'message' => $message,
                'rule' => $rule->load('department:id,name,code,is_active'),
            ], 201);
        }

        return back()->with('success', $message);
    }

    public function updateRule(Request $request, DepartmentAssignmentRule $rule): JsonResponse|RedirectResponse
    {
        $this->authorizeEdit($request);
        $this->guardCompany((int) $rule->company_id);

        $validated = $this->validateRulePayload($request, (int) $rule->company_id, (int) $rule->id);
        $rule->update($validated);

        $message = __('Mapping rule ":pattern" updated.', ['pattern' => $rule->patternLabel()]);
        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'message' => $message,
                'rule' => $rule->fresh()->load('department:id,name,code,is_active'),
            ]);
        }

        return back()->with('success', $message);
    }

    public function destroyRule(Request $request, DepartmentAssignmentRule $rule): JsonResponse|RedirectResponse
    {
        $this->authorizeEdit($request);
        $this->guardCompany((int) $rule->company_id);

        $label = $rule->patternLabel();
        $rule->delete();

        $message = __('Mapping rule ":pattern" removed.', ['pattern' => $label]);
        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['message' => $message]);
        }

        return back()->with('success', $message);
    }

    public function bootstrapDefaults(Request $request): JsonResponse|RedirectResponse
    {
        $this->authorizeEdit($request);
        $companyId = $this->companyId();
        $this->guardCompany($companyId);

        $counts = $this->assignments->bootstrapDefaultsForCompany($companyId);
        $message = __('Initialized :rules rule(s) and :departments missing department(s).', [
            'rules' => $counts['rules_created'],
            'departments' => $counts['departments_created'],
        ]);

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['message' => $message, ...$counts]);
        }

        return back()->with('success', $message);
    }

    public function testMatch(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Department::class);
        $companyId = $this->companyId();
        $this->guardCompany($companyId);

        $code = (string) $request->input('employee_code', '');
        $match = $this->assignments->resolveMatch($companyId, $code);

        return response()->json([
            'normalized_code' => $match['normalized_code'],
            'matched' => $match['matched'],
            'is_fallback' => $match['is_fallback'],
            'pattern_label' => $match['pattern_label'],
            'department_id' => $match['department_id'],
            'department_name' => $match['department']?->name,
            'matched_inactive_department' => $match['matched_inactive_department'],
        ]);
    }

    public function previewSync(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Department::class);
        $companyId = $this->companyId();
        $this->guardCompany($companyId);

        $includeManual = $request->boolean('include_manual');
        $applyFallback = $request->boolean('apply_fallback');

        $preview = $this->assignments->previewSync($companyId, $includeManual, $applyFallback);

        return response()->json([
            'counts' => $preview['counts'],
            'rows' => $preview['rows'],
            'missing_prefix_groups' => $preview['missing_prefix_groups'],
            'unmatched_employees' => $preview['unmatched_employees'],
        ]);
    }

    public function applySync(Request $request): JsonResponse|RedirectResponse
    {
        $this->authorizeEdit($request);
        $companyId = $this->companyId();
        $this->guardCompany($companyId);

        $data = $request->validate([
            'employee_ids' => ['nullable', 'array'],
            'employee_ids.*' => ['integer'],
            'include_manual' => ['sometimes', 'boolean'],
            'apply_fallback' => ['sometimes', 'boolean'],
            'confirmed' => ['required', 'accepted'],
        ], [
            'confirmed.accepted' => __('Please confirm before applying bulk department updates.'),
        ]);

        $selectedIds = isset($data['employee_ids']) && is_array($data['employee_ids'])
            ? array_values(array_map('intval', $data['employee_ids']))
            : null;
        $includeManual = $request->boolean('include_manual');
        $applyFallback = $request->boolean('apply_fallback');

        $summary = $this->assignments->applySync(
            $companyId,
            $request->user(),
            $selectedIds,
            $includeManual,
            $applyFallback,
        );

        $message = __('Sync finished: :updated updated, :unchanged unchanged, :skipped manual override(s) skipped, :unmatched unmatched.', [
            'updated' => $summary['updated'],
            'unchanged' => $summary['unchanged'],
            'skipped' => $summary['skipped_manual'],
            'unmatched' => $summary['unmatched'],
        ]);

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'message' => $message,
                'summary' => $summary,
                'preview' => $this->assignments->previewSync($companyId, $includeManual, $applyFallback),
            ]);
        }

        return back()->with('success', $message);
    }

    private function authorizeEdit(Request $request): void
    {
        abort_unless($request->user()->hasAnyPermission(['departments.settings', 'departments.edit']), 403);
    }

    /**
     * @return array{department_id: int, prefix: string, code_pattern: string, priority: int, is_active: bool, notes: ?string}
     */
    private function validateRulePayload(Request $request, int $companyId, ?int $ignoreRuleId = null): array
    {
        $data = $request->validate([
            'department_id' => ['required', 'integer', 'exists:departments,id'],
            'prefix' => ['nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9_-]*$/'],
            'code_pattern' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/'],
            'priority' => ['nullable', 'integer', 'min:1', 'max:9999'],
            'is_active' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $department = Department::query()
            ->where('company_id', $companyId)
            ->find((int) $data['department_id']);
        if (! $department) {
            throw ValidationException::withMessages([
                'department_id' => __('Select a department belonging to this company.'),
            ]);
        }

        $prefix = $this->assignments->normalizeSegment($data['prefix'] ?? '');
        $codePattern = $this->assignments->normalizeSegment($data['code_pattern']);

        $duplicate = DepartmentAssignmentRule::query()
            ->where('company_id', $companyId)
            ->where('prefix', $prefix)
            ->where('code_pattern', $codePattern)
            ->when($ignoreRuleId, fn ($query) => $query->where('id', '!=', $ignoreRuleId))
            ->exists();

        if ($duplicate) {
            $label = $prefix !== '' ? "{$prefix} + {$codePattern}" : $codePattern;
            throw ValidationException::withMessages([
                'code_pattern' => __('A rule for ":pattern" already exists in this company.', ['pattern' => $label]),
            ]);
        }

        return [
            'department_id' => (int) $department->id,
            'prefix' => $prefix,
            'code_pattern' => $codePattern,
            'priority' => (int) ($data['priority'] ?? 50),
            'is_active' => $request->has('is_active') ? $request->boolean('is_active') : true,
            'notes' => filled($data['notes'] ?? null) ? trim((string) $data['notes']) : null,
        ];
    }

    private function assertUniqueDepartment(int $companyId, string $name, string $code, ?int $ignoreId = null): void
    {
        $cleanCode = strtoupper(trim($code));
        $cleanName = mb_strtolower(trim($name));

        $codeExists = Department::query()
            ->where('company_id', $companyId)
            ->whereRaw('UPPER(code) = ?', [$cleanCode])
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists();
        if ($codeExists) {
            throw ValidationException::withMessages([
                'code' => __('Department code ":code" already exists.', ['code' => $cleanCode]),
            ]);
        }

        $nameExists = Department::query()
            ->where('company_id', $companyId)
            ->whereRaw('LOWER(name) = ?', [$cleanName])
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists();
        if ($nameExists) {
            throw ValidationException::withMessages([
                'name' => __('Department ":name" already exists.', ['name' => trim($name)]),
            ]);
        }
    }
}
