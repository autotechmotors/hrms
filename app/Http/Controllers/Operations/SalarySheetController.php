<?php

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Operations\Concerns\UsesWorkspace;
use App\Models\Advance;
use App\Models\AttendanceDay;
use App\Models\Department;
use App\Models\Employee;
use App\Models\SalarySheet;
use App\Models\SalarySheetDraft;
use App\Models\SalarySheetDraftEvent;
use App\Models\SalarySheetLine;
use App\Models\User;
use App\Notifications\SalarySheetNotice;
use App\Services\AccessScope;
use App\Services\Operations\AdvanceRecoveryService;
use App\Services\Operations\AttendanceCalculator;
use App\Services\Operations\AttendanceListExporter;
use App\Services\Operations\AttendanceSessions;
use App\Services\Operations\KotakBankExporter;
use App\Services\Operations\MonthlySalaryService;
use App\Services\Operations\PayDayMath;
use App\Services\Operations\PieceSalaryImport;
use App\Services\Operations\SalaryPreviewService;
use App\Services\Operations\SalarySheetBuilder;
use App\Services\Operations\SalarySheetExporter;
use App\Support\PayAccess;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection as ModelCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SalarySheetController extends Controller implements HasMiddleware
{
    use UsesWorkspace;

    public static function middleware(): array
    {
        return [function (Request $request, \Closure $next) {
            $user = $request->user();
            // An unlinked manager has no reporting tree. Never fall back to company scope.
            abort_if($user && $user->hasRole('manager') && ! $user->employee
                && ! PayAccess::canSeeAllSalaryDepartments($user) && ! $user->hasRole('payroll-admin'), 403);

            return $next($request);
        }];
    }

    public function __construct(
        private readonly SalarySheetBuilder $builder,
        private readonly SalarySheetExporter $exporter,
        private readonly AttendanceListExporter $attendanceExporter,
        private readonly PayDayMath $pay,
        private readonly SalaryPreviewService $preview,
        private readonly AdvanceRecoveryService $recoveries,
        private readonly PieceSalaryImport $pieceImport,
        private readonly MonthlySalaryService $monthly,
    ) {}

    public function index(Request $request): View
    {
        $this->authorizeAny('salary.view', 'salary.draft', 'salary.decide', 'salary.manage');
        $user = $request->user();
        $selfOnly = PayAccess::selfSalary($user);
        $isSuperAdmin = $user->isSuperAdmin();
        $departments = $selfOnly
            ? collect()
            : $this->salaryDropdownDepartments($user);

        $hasExplicitInput = $request->has('department_ids') || $request->has('department_id') || $request->boolean('depts_empty');
        $deptScope = $selfOnly
            ? ['ids' => [], 'all' => false, 'raw' => [], 'departments' => collect(), 'label' => '', 'single' => null, 'not_available' => false]
            : $this->resolveDepartmentScope($request, $departments, ! $hasExplicitInput);
        $selected = (int) ($deptScope['single']?->id ?? ($deptScope['ids'][0] ?? 0));
        $typeFilter = in_array((string) $request->input('type', 'all'), ['all', 'piece', 'hours'], true)
            ? (string) $request->input('type', 'all')
            : 'all';
        $findQuery = trim((string) $request->input('find', ''));

        $canDecide = ! $selfOnly && PayAccess::canDecideSalary($user);
        $canDraftEdit = ! $selfOnly && PayAccess::canEditSalaryDraft($user);
        $canDelete = ! $selfOnly && $user->hasPermission('salary.manage');

        if ($selfOnly) {
            $sheets = $this->history($request);
            $months = collect();
        } else {
            $sheets = collect();
            $months = $this->monthly->summaryRows(
                $user,
                $this->companyId(),
                trim((string) $request->input('q', '')),
            );
        }

        if ($request->ajax() || $request->boolean('partial')) {
            if ($selfOnly) {
                return view('operations.salary-sheets._history', [
                    'sheets' => $sheets,
                    'canDecide' => $canDecide,
                    'canDelete' => $canDelete,
                    'selfOnly' => true,
                ]);
            }

            return view('operations.salary-sheets._monthly', [
                'months' => $months,
                'isSuperAdmin' => $isSuperAdmin,
            ]);
        }

        $today = now()->toDateString();
        $starts = (string) $request->input('starts_on', now()->startOfMonth()->toDateString());
        $ends = (string) $request->input('ends_on', $today);
        if ($ends > $today) {
            $ends = $today;
        }
        if ($starts > $ends) {
            $starts = Carbon::parse($ends)->startOfMonth()->toDateString();
        }
        [$startDate, $endDate] = $this->resolveRange($starts, $ends);

        $previewSummary = (! $selfOnly && ! ($deptScope['not_available'] ?? false) && $deptScope['ids'] !== [])
            ? $this->peopleFor($request, $deptScope['ids'], $startDate, $endDate)
            : ['people' => collect(), 'hours_total' => 0.0, 'piece_total' => 0.0, 'hours_count' => 0, 'piece_count' => 0];

        $this->storeSalaryReturnUrl($request);

        return view('operations.salary-sheets.index', [
            'departments' => $departments,
            'selected' => $selected,
            'selectedValues' => $deptScope['raw'],
            'selectedAll' => $deptScope['all'],
            'hasDepartmentSelection' => $deptScope['ids'] !== [] || $request->boolean('depts_empty'),
            'deptNotAvailable' => (bool) ($deptScope['not_available'] ?? false),
            'showDepartmentTag' => count($deptScope['ids']) > 1,
            'people' => $previewSummary['people'],
            'previewSummary' => $previewSummary,
            'sheets' => $sheets,
            'months' => $months,
            'canGenerate' => $canDraftEdit || $canDecide,
            'canDraftEdit' => $canDraftEdit,
            'canDecide' => $canDecide,
            'canDelete' => $canDelete,
            'isSuperAdmin' => $isSuperAdmin,
            'selfOnly' => $selfOnly,
            'starts' => $starts,
            'ends' => $ends,
            'maxDate' => $today,
            'typeFilter' => $typeFilter,
            'findQuery' => $findQuery,
        ]);
    }

    /** Refresh only rent, without recalculating attendance or discarding unsaved inputs. */
    private function rentSnapshot(Request $request, array $departmentIds, Carbon $start, Carbon $end): JsonResponse
    {
        $people = $this->salaryActiveEmployees($request->user())
            ->whereIn('department_id', $departmentIds)
            ->whereHas('rents', fn ($query) => $query->where('effective_month', '<=', $end->format('Y-m')))
            ->with('employmentStatus')
            ->get(['id', 'employment_status_id', 'first_name', 'middle_name', 'last_name']);
        $partitions = app(\App\Services\Operations\EmployeeRentService::class)->partitionForEmployees($people, $end, replacingFrom: $start);
        $version = hash('sha256', json_encode($partitions, JSON_THROW_ON_ERROR));
        if ($request->input('rent_version') === $version) {
            return response()->json(['version' => $version]);
        }

        $rows = [];
        foreach ($people as $person) {
            $rentInfo = $partitions[$person->id];
            $rows[$person->id] = [
                'amount' => $rentInfo['total_pending'],
                'html' => view('operations.salary-sheets._rent', compact('person', 'rentInfo'))->render(),
            ];
        }

        return response()->json(['version' => $version, 'rows' => $rows]);
    }

    public function people(Request $request): View|JsonResponse
    {
        $this->authorizeAny('salary.view', 'salary.draft', 'salary.manage', 'salary.decide');
        abort_if(PayAccess::selfSalary($request->user()), 403);
        $user = $request->user();
        $departments = $this->salaryDropdownDepartments($user);
        $deptScope = $this->resolveDepartmentScope($request, $departments, false);
        [$startDate, $endDate] = $this->resolveRange($request->input('starts_on'), $request->input('ends_on'));
        $deptNotAvailable = (bool) ($deptScope['not_available'] ?? false);
        if ($request->boolean('rent_only')) {
            abort_if($deptNotAvailable, 403);

            return $this->rentSnapshot($request, $deptScope['ids'], $startDate, $endDate);
        }
        $previewSummary = (! $deptNotAvailable && $deptScope['ids'] !== [])
            ? $this->peopleFor($request, $deptScope['ids'], $startDate, $endDate)
            : ['people' => collect(), 'hours_total' => 0.0, 'piece_total' => 0.0, 'hours_count' => 0, 'piece_count' => 0];

        $typeFilter = in_array((string) $request->input('type', 'all'), ['all', 'piece', 'hours'], true)
            ? (string) $request->input('type', 'all')
            : 'all';
        $findQuery = trim((string) $request->input('find', ''));

        return view('operations.salary-sheets._people', [
            'people' => $previewSummary['people'],
            'previewSummary' => $previewSummary,
            'hasSelection' => $deptScope['ids'] !== [] || $deptNotAvailable,
            'deptNotAvailable' => $deptNotAvailable,
            'selectedValues' => $deptScope['raw'],
            'showDepartmentTag' => count($deptScope['ids']) > 1,
            'canDraftEdit' => PayAccess::canEditSalaryDraft($user),
            'canDecide' => PayAccess::canDecideSalary($user),
            'typeFilter' => $typeFilter,
            'findQuery' => $findQuery,
        ]);
    }

    /**
     * Load a single employee's full attendance day-grid & advance breakdown preview modal via AJAX
     * (reusing the same layout/math as `/salary-sheets/{sheet}` without persisting a sheet).
     */
    public function previewEmployee(Request $request): View
    {
        $this->authorizeAny('salary.view', 'salary.draft', 'salary.manage', 'salary.decide');
        abort_if(PayAccess::selfSalary($request->user()), 403);

        $data = $request->validate([
            'employee_id' => ['required', 'integer'],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['required', 'date', 'after_or_equal:starts_on'],
            'piece_amount' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'advance_deduction' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'rent_amount' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'return_to' => ['nullable', 'string', 'max:2000'],
        ]);

        [$start, $end] = $this->resolveRange($data['starts_on'], $data['ends_on']);
        abort_unless($start && $end, 422, 'Choose 31 days or fewer. One sheet covers up to 31 days.');

        $employee = $this->salaryActiveEmployees($request->user())->findOrFail((int) $data['employee_id']);
        $pieceInput = $employee->isPieceSalary()
            ? ['amount' => round((float) ($data['piece_amount'] ?? 0), 2)]
            : null;
        $advanceOverride = array_key_exists('advance_deduction', $data) && $data['advance_deduction'] !== null && $data['advance_deduction'] !== ''
            ? round((float) $data['advance_deduction'], 2)
            : null;
        $rentOverride = array_key_exists('rent_amount', $data) && $data['rent_amount'] !== null && $data['rent_amount'] !== ''
            ? round((float) $data['rent_amount'], 2)
            : null;

        return view(
            'operations.salary-sheets._preview-employee',
            $this->builder->previewLine($employee, $start, $end, $pieceInput, $advanceOverride, $rentOverride),
        );
    }

    /**
     * Find or create a single-employee SalarySheet for the chosen dates (with optional live
     * piece_amount, advance_deduction, and rent_amount from `.sg-people-wrap`) and open `/salary-sheets/{sheet}`.
     */
    public function openEmployee(Request $request): JsonResponse|RedirectResponse
    {
        $this->authorizeAny('salary.draft', 'salary.manage', 'salary.decide');
        abort_if(PayAccess::selfSalary($request->user()), 403);

        $data = $request->validate([
            'employee_id' => ['required', 'integer'],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['required', 'date', 'after_or_equal:starts_on'],
            'piece_amount' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'advance_deduction' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'rent_amount' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'return_to' => ['nullable', 'string', 'max:2000'],
        ]);

        [$start, $end] = $this->resolveRange($data['starts_on'], $data['ends_on']);
        if (! $start || ! $end) {
            $message = 'Choose 31 days or fewer. One sheet covers up to 31 days.';
            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 422);
            }

            return back()->withErrors(['ends_on' => $message]);
        }

        $employee = $this->salaryActiveEmployees($request->user())
            ->with(['department:id,name', 'currentSalary'])
            ->findOrFail((int) $data['employee_id']);

        if (! $employee->isHoursSalary() && ! $employee->isPieceSalary()) {
            $message = $employee->full_name.' ('.$employee->employee_code.') needs a salary type on the employee profile first.';
            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 422);
            }

            return back()->withErrors(['employee_id' => $message]);
        }

        $companyId = (int) $employee->company_id;
        $savedDraft = SalarySheetDraft::query()
            ->where('company_id', $companyId)
            ->where('employee_id', $employee->id)
            ->whereDate('starts_on', $start->toDateString())
            ->whereDate('ends_on', $end->toDateString())
            ->first();

        $hasPieceInput = array_key_exists('piece_amount', $data) && $data['piece_amount'] !== null && $data['piece_amount'] !== '';
        $pieceValue = $hasPieceInput
            ? round((float) $data['piece_amount'], 2)
            : ($savedDraft && $savedDraft->piece_amount !== null ? round((float) $savedDraft->piece_amount, 2) : 0.0);
        $pieceInput = $employee->isPieceSalary() ? ['amount' => $pieceValue] : null;
        $hasAdvanceInput = array_key_exists('advance_deduction', $data) && $data['advance_deduction'] !== null && $data['advance_deduction'] !== '';
        $advanceOverride = null;
        if ($hasAdvanceInput) {
            $advanceOverride = round((float) $data['advance_deduction'], 2);
        } elseif ($savedDraft && $savedDraft->advance_deduction !== null) {
            $empAdvances = Advance::query()
                ->where('employee_id', $employee->id)
                ->where('status', 'active')
                ->where('balance', '>', 0)
                ->get(['id', 'amount', 'balance', 'status', 'decided_at', 'created_at']);
            $totalPending = round((float) $empAdvances->sum('balance'), 2);
            $advanceOverride = \App\Support\PayrollMath::resolveDraftDeduction(
                $empAdvances,
                (float) $savedDraft->advance_deduction,
                $savedDraft->edited_at,
                $totalPending,
                $totalPending,
            );
        }
        $hasRentInput = array_key_exists('rent_amount', $data) && $data['rent_amount'] !== null && $data['rent_amount'] !== '';
        $rentOverride = $hasRentInput ? round((float) $data['rent_amount'], 2) : null;

        // 1. Reuse an existing pending single-employee sheet for these exact dates and sync row drafts.
        $pendingSheet = SalarySheet::query()
            ->where('company_id', $companyId)
            ->whereDate('starts_on', $start->toDateString())
            ->whereDate('ends_on', $end->toDateString())
            ->where('status', 'pending')
            ->whereHas('lines', fn ($query) => $query->where('employee_id', $employee->id))
            ->has('lines', '=', 1)
            ->latest('id')
            ->first();

        if ($pendingSheet) {
            $this->builder->syncPendingSingleLine($pendingSheet, $employee, $pieceInput, $advanceOverride, $request->user()->id, $rentOverride);
            $sheet = $pendingSheet;
        } else {
            // 2. If any approved sheet already overlaps this employee & dates, open it directly (never duplicate).
            $approvedOverlaps = $this->monthly->approvedOverlapsForEmployees($companyId, [(int) $employee->id], $start, $end);
            if (isset($approvedOverlaps[(int) $employee->id])) {
                $sheet = SalarySheet::query()->findOrFail((int) $approvedOverlaps[(int) $employee->id]['sheet_id']);
            } else {
                $piecePay = $pieceInput !== null ? [(int) $employee->id => $pieceInput] : [];
                $advanceOverrides = $advanceOverride !== null ? [(int) $employee->id => $advanceOverride] : [];
                $rentAmounts = $rentOverride !== null ? [(int) $employee->id => $rentOverride] : [];
                $sheet = $this->builder->make(
                    $companyId,
                    $employee->department_id ? (int) $employee->department_id : null,
                    [(int) $employee->id],
                    $start->toDateString(),
                    $end->toDateString(),
                    $request->user()->id,
                    $employee->full_name.' · '.$employee->employee_code,
                    $piecePay,
                    $advanceOverrides,
                    $rentAmounts,
                );
                $this->notify($sheet, 'requested', $request->user()->id);
            }
        }

        $safeReturnTo = $this->sanitizeSalaryReturnUrl($data['return_to'] ?? null, $request);
        if ($safeReturnTo !== null) {
            $request->session()->put($this->salaryReturnSessionKey(), $safeReturnTo);
        }

        $target = $safeReturnTo !== null
            ? route('salary-sheets.show', ['salarySheet' => $sheet->id, 'return_to' => $safeReturnTo])
            : route('salary-sheets.show', $sheet);
        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'sheet_id' => $sheet->id,
                'redirect' => $target,
            ]);
        }

        return redirect()->to($target);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeAny('salary.manage');
        $validated = $this->validateBulkSelection($request, false);
        $data = $validated['data'];
        $start = $validated['start'];
        $end = $validated['end'];
        $deptScope = $validated['deptScope'];
        $companyId = $validated['companyId'];
        $allowed = $validated['allowed'];
        $piecePay = $validated['piecePay'];
        $advanceOverrides = $validated['advanceOverrides'];
        $rentAmounts = $validated['rentAmounts'];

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
            $advanceOverrides,
            $rentAmounts,
        );

        $this->notify($sheet, 'requested', $request->user()->id);

        $status = 'Salary request sent. The accountant can approve it, or reject it with a reason.';

        return redirect()
            ->route('salary-sheets.show', $sheet)
            ->with('status', $status);
    }

    public function saveDraft(Request $request): JsonResponse
    {
        $this->authorizeAny('salary.draft', 'salary.manage', 'salary.decide');
        $user = $request->user();
        abort_if(PayAccess::selfSalary($user), 403);

        $amount = ['nullable', 'numeric', 'min:0', 'max:99999999.99'];
        $data = $request->validate([
            'starts_on' => ['required', 'date'],
            'ends_on' => ['required', 'date', 'after_or_equal:starts_on'],
            'employee_id' => ['required', 'integer'],
            'piece_amount' => $amount,
            'advance_deduction' => $amount,
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        [$start, $end] = $this->resolveRange($data['starts_on'], $data['ends_on']);
        if (! $start || ! $end) {
            return response()->json(['message' => 'Choose 31 days or fewer. One sheet covers up to 31 days.'], 422);
        }

        $drafts = $this->persistSalaryDrafts($user, $start, $end, collect([(int) $data['employee_id'] => $data]));

        return response()->json($drafts->first());
    }

    /** Persist the matched import rows or a single manual edit for this exact period. */
    private function persistSalaryDrafts(User $user, Carbon $start, Carbon $end, Collection $rows, ?array $departmentIds = null): Collection
    {
        $ids = $rows->keys()->all();
        $companyId = $this->companyId();
        $drafts = DB::transaction(function () use ($companyId, $user, $rows, $ids, $start, $end, $departmentIds) {
            $employees = $this->salaryActiveEmployees($user)->whereKey($ids)
                ->when($departmentIds !== null, fn ($query) => $query->whereIn('department_id', $departmentIds))
                ->reorder('id')->lockForUpdate()->get()->keyBy('id');
            abort_if($employees->count() !== count($ids), 403, 'Not available — you do not have access to this employee or department.');
            if ($this->monthly->approvedOverlapsForEmployees($companyId, $ids, $start, $end) !== []) {
                throw ValidationException::withMessages(['rows' => 'Salary is already approved for these dates and cannot be changed.']);
            }

            $balances = Advance::query()->whereIn('employee_id', $ids)
                ->where('status', 'active')->where('balance', '>', 0)
                ->lockForUpdate()->get(['employee_id', 'balance', 'status', 'decided_at', 'created_at'])->groupBy('employee_id');
            $existing = SalarySheetDraft::query()
                ->where('company_id', $companyId)->whereIn('employee_id', $ids)
                ->whereDate('starts_on', $start)->whereDate('ends_on', $end)
                ->lockForUpdate()->get()->keyBy('employee_id');

            $saved = new ModelCollection;
            foreach ($employees as $employee) {
                $data = $rows->get($employee->id);
                $row = $existing->get($employee->id);
                $maxPending = round((float) $balances->get($employee->id)?->sum('balance'), 2);
                $hasDeduction = isset($data['advance_deduction']);
                $hasPiece = isset($data['piece_amount']);
                if ((! $hasPiece && ! $hasDeduction) || ($hasPiece && ! $employee->isPieceSalary())) {
                    throw ValidationException::withMessages(['rows' => 'Check the draft amounts for '.$employee->employee_code.'.']);
                }
                $newDeduction = $hasDeduction ? round(min((float) $data['advance_deduction'], $maxPending), 2) : null;
                $newPiece = $hasPiece ? round((float) $data['piece_amount'], 2) : null;
                $oldDeduction = $row?->advance_deduction !== null ? round((float) $row->advance_deduction, 2) : $maxPending;
                $oldPiece = $row?->piece_amount !== null ? round((float) $row->piece_amount, 2) : null;

                if (! $row) {
                    $row = new SalarySheetDraft([
                        'company_id' => $companyId,
                        'department_id' => $employee->department_id,
                        'employee_id' => $employee->id,
                        'starts_on' => $start->toDateString(),
                        'ends_on' => $end->toDateString(),
                    ]);
                }

                if ($hasDeduction) {
                    $row->advance_deduction = $newDeduction;
                } elseif ($row->advance_deduction !== null) {
                    // Preserve the effective deduction before moving the draft's edit timestamp.
                    $row->advance_deduction = \App\Support\PayrollMath::resolveDraftDeduction(
                        $balances->get($employee->id, collect()), (float) $row->advance_deduction,
                        $row->edited_at, $maxPending, $maxPending,
                    );
                }
                if ($hasPiece) {
                    $row->piece_amount = $newPiece;
                }
                $row->department_id = $employee->department_id;
                $row->edited_by = $user->id;
                $row->edited_at = now();
                $row->save();

                SalarySheetDraftEvent::query()->create([
                    'salary_sheet_draft_id' => $row->id,
                    'company_id' => $companyId,
                    'employee_id' => $employee->id,
                    'starts_on' => $start->toDateString(),
                    'ends_on' => $end->toDateString(),
                    'old_deduction' => $hasDeduction ? $oldDeduction : null,
                    'new_deduction' => $hasDeduction ? $newDeduction : null,
                    'old_piece_amount' => $hasPiece ? $oldPiece : null,
                    'new_piece_amount' => $hasPiece ? $newPiece : null,
                    'note' => isset($data['note']) && trim((string) $data['note']) !== '' ? trim((string) $data['note']) : 'Saved draft from salary sheet table',
                    'edited_by' => $user->id,
                    'created_at' => now(),
                ]);
                $saved->push($row);
            }

            return $saved;
        });

        $drafts->load(['employee', 'editor.employee', 'events' => fn ($query) => $query->limit(10), 'events.editor.employee']);
        return $drafts->map(fn (SalarySheetDraft $draft) => $this->draftResult($draft, $start, $end))->keyBy('employee_id');
    }

    private function draftResult(SalarySheetDraft $draft, Carbon $start, Carbon $end): array
    {
        $employee = $draft->employee;
        $events = $draft->events->take(10)->map(function (SalarySheetDraftEvent $event): array {
            $actor = \App\Support\PayrollMath::actorSummary($event->editor, $event->created_at);

            return [
                'old_deduction' => $event->old_deduction !== null ? round((float) $event->old_deduction, 2) : null,
                'new_deduction' => $event->new_deduction !== null ? round((float) $event->new_deduction, 2) : null,
                'old_piece_amount' => $event->old_piece_amount !== null ? round((float) $event->old_piece_amount, 2) : null,
                'new_piece_amount' => $event->new_piece_amount !== null ? round((float) $event->new_piece_amount, 2) : null,
                'note' => (string) ($event->note ?? ''),
                'editor_name' => $actor['name'],
                'editor_code' => $actor['code'],
                'edited_at_label' => $actor['at'],
            ];
        })->values()->all();

        $editorSummary = \App\Support\PayrollMath::actorSummary($draft->editor, $draft->edited_at);

        return [
            'message' => 'Draft saved for '.$employee->full_name.' ('.$start->format('d M').' – '.$end->format('d M Y').').',
            'employee_id' => (int) $employee->id,
            'advance_deduction' => $draft->advance_deduction !== null ? round((float) $draft->advance_deduction, 2) : null,
            'piece_amount' => $draft->piece_amount !== null ? round((float) $draft->piece_amount, 2) : null,
            'editor' => $editorSummary,
            'events' => $events,
        ];
    }

    /**
     * Confirm & directly approve selected employees' salary for a date range up to today,
     * rejecting any date-range overlap with previously approved salaries (e.g. half-month protection).
     */
    public function confirmBulk(Request $request): JsonResponse
    {
        $this->authorizeAny('salary.decide');
        abort_if(PayAccess::selfSalary($request->user()), 403);

        try {
            $validated = $this->validateBulkSelection($request, true);
        } catch (ValidationException $exception) {
            $errors = $exception->errors();

            return response()->json([
                'message' => (string) collect($errors)->flatten()->first(),
                'errors' => $errors,
            ], 422);
        }

        $user = $request->user();
        $start = $validated['start'];
        $end = $validated['end'];
        $deptScope = $validated['deptScope'];
        $companyId = $validated['companyId'];
        $allowed = $validated['allowed'];
        $piecePay = $validated['piecePay'];
        $advanceOverrides = $validated['advanceOverrides'];
        $rentAmounts = $validated['rentAmounts'];
        $reviewOk = $request->boolean('review_ok');

        $reviewError = null;
        $overlapError = null;
        $sheet = null;

        DB::transaction(function () use ($companyId, $deptScope, $allowed, $start, $end, $user, $piecePay, $advanceOverrides, $rentAmounts, $reviewOk, &$reviewError, &$overlapError, &$sheet): void {
            // Lock open advances for selected employees to prevent concurrent duplicate deductions.
            Advance::query()
                ->whereIn('employee_id', $allowed)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $lockedOverlaps = $this->monthly->approvedOverlapsForEmployees($companyId, $allowed, $start, $end);
            if ($lockedOverlaps !== []) {
                $overlapError = 'Already approved salary exists on selected dates. Refresh and choose unpaid dates only.';

                return;
            }

            // Release any pending draft sheets covering these employees (full or partial drafts) so planned advance/rent reservations never double-post.
            $pendingDrafts = SalarySheet::query()
                ->where('company_id', $companyId)
                ->where('status', 'pending')
                ->whereDate('starts_on', '<=', $end->toDateString())
                ->whereDate('ends_on', '>=', $start->toDateString())
                ->whereHas('lines', fn ($query) => $query->whereIn('employee_id', $allowed))
                ->with('lines')
                ->lockForUpdate()
                ->get();

            $rentService = app(\App\Services\Operations\EmployeeRentService::class);
            foreach ($pendingDrafts as $draft) {
                $draftEmployeeIds = $draft->lines->pluck('employee_id')->map(fn ($id) => (int) $id)->all();
                $allDraftEmployeesIncluded = array_diff($draftEmployeeIds, $allowed) === [];
                if ($allDraftEmployeesIncluded) {
                    $this->recoveries->cancelSheet($draft, $user->id);
                    $rentService->cancelSheet($draft);
                    $draft->lines()->delete();
                    $draft->delete();

                    continue;
                }

                $intersect = array_values(array_intersect($draftEmployeeIds, $allowed));
                if ($intersect !== []) {
                    \App\Models\AdvanceRecovery::query()
                        ->where('salary_sheet_id', $draft->id)
                        ->whereIn('employee_id', $intersect)
                        ->where('status', 'planned')
                        ->lockForUpdate()
                        ->update(['status' => 'cancelled', 'amount' => 0]);
                    \App\Models\SalarySheetRent::query()
                        ->where('salary_sheet_id', $draft->id)
                        ->whereIn('employee_id', $intersect)
                        ->where('status', 'planned')
                        ->lockForUpdate()
                        ->update(['status' => 'cancelled', 'amount' => 0]);
                    $draft->lines()->whereIn('employee_id', $intersect)->delete();
                }
            }

            $created = $this->builder->make(
                $companyId,
                $deptScope['single'] ? (int) $deptScope['single']->id : null,
                $allowed,
                $start->toDateString(),
                $end->toDateString(),
                $user->id,
                $deptScope['label'],
                $piecePay,
                $advanceOverrides,
                $rentAmounts,
            );

            if (! $reviewOk) {
                $created->loadMissing('lines.employee');
                $negative = $created->lines->filter(fn (SalarySheetLine $line) => (float) $line->net < 0);
                if ($negative->isNotEmpty()) {
                    $names = $negative->map(fn (SalarySheetLine $line) => $line->employee?->full_name ?: 'Employee')->implode(', ');
                    $reviewError = 'Advance deduction exceeds payable salary for '.$names.'. Confirm anyway to carry the balance cleanly.';
                    $this->recoveries->cancelSheet($created, $user->id);
                    $rentService->cancelSheet($created);
                    $created->lines()->delete();
                    $created->delete();

                    return;
                }
            }

            $created->update([
                'status' => 'approved',
                'decided_by' => $user->id,
                'decided_at' => now(),
            ]);
            $this->builder->settleAdvances($created, $user->id);
            $sheet = $created;
        });

        if ($overlapError !== null) {
            return response()->json([
                'message' => $overlapError,
                'errors' => ['overlap' => [$overlapError]],
            ], 422);
        }

        if ($reviewError !== null || ! $sheet) {
            return response()->json([
                'message' => $reviewError ?: 'Could not confirm salary.',
                'review' => true,
            ], 422);
        }

        $this->notify($sheet->fresh(['author', 'decider']), 'approved', $user->id);

        $previewSummary = $this->peopleFor($request, $deptScope['ids'], $start, $end);
        $peopleHtml = view('operations.salary-sheets._people', [
            'people' => $previewSummary['people'],
            'previewSummary' => $previewSummary,
            'hasSelection' => $deptScope['ids'] !== [],
            'deptNotAvailable' => (bool) ($deptScope['not_available'] ?? false),
            'showDepartmentTag' => count($deptScope['ids']) > 1,
            'canDraftEdit' => PayAccess::canEditSalaryDraft($user),
            'canDecide' => PayAccess::canDecideSalary($user),
        ])->render();

        $months = $this->monthly->summaryRows(
            $user,
            $this->companyId(),
            trim((string) $request->input('q', '')),
        );
        $monthlyHtml = view('operations.salary-sheets._monthly', [
            'months' => $months,
            'isSuperAdmin' => $user->isSuperAdmin(),
        ])->render();

        return response()->json([
            'message' => count($allowed).' '.(count($allowed) === 1 ? 'employee' : 'employees').' confirmed & approved for '.$start->format('d M').' – '.$end->format('d M Y').'.',
            'sheet_id' => $sheet->id,
            'people_html' => $peopleHtml,
            'monthly_html' => $monthlyHtml,
        ]);
    }

    /**
     * Filter dropdown options (Departments first, Employees filtered by selected department)
     * for the Monthly Approved Payroll View popup modal.
     */
    public function monthOptions(Request $request, string $month): JsonResponse
    {
        $this->authorizeAny('salary.view', 'salary.draft', 'salary.decide', 'salary.manage');
        abort_if(PayAccess::selfSalary($request->user()), 403);

        $departmentId = $request->filled('department_id') ? (int) $request->input('department_id') : null;

        return response()->json(
            $this->monthly->monthFilterOptions($request->user(), $this->companyId(), $month, $departmentId),
        );
    }

    /**
     * Approved employee salary records inside the selected month popup modal.
     */
    public function monthRecords(Request $request, string $month): View
    {
        $this->authorizeAny('salary.view', 'salary.draft', 'salary.decide', 'salary.manage');
        abort_if(PayAccess::selfSalary($request->user()), 403);

        $user = $request->user();
        $departmentId = $request->filled('department_id') ? (int) $request->input('department_id') : null;
        $employeeId = $request->filled('employee_id') ? (int) $request->input('employee_id') : null;
        $period = $this->monthly->parseMonth($month);
        $lines = $this->monthly->monthLines($user, $this->companyId(), $month, $departmentId, $employeeId);

        return view('operations.salary-sheets._month-records', [
            'month' => $month,
            'period' => $period,
            'lines' => $lines,
            'summary' => $this->monthly->summarizeLines($lines),
            'isSuperAdmin' => $user->isSuperAdmin(),
        ]);
    }

    public function monthKotak(Request $request, string $month): StreamedResponse|RedirectResponse
    {
        return $this->downloadMonthExport($request, $month, KotakBankExporter::FORMAT_KOTAK);
    }

    public function monthOther(Request $request, string $month): StreamedResponse|RedirectResponse
    {
        return $this->downloadMonthExport($request, $month, KotakBankExporter::FORMAT_OTHER);
    }

    public function monthPayout(Request $request, string $month): StreamedResponse|RedirectResponse
    {
        return $this->downloadMonthExport($request, $month, 'payout');
    }

    /**
     * Super Admin only: remove a wrongly generated approved employee salary line from the monthly register,
     * reversing any posted advance recoveries so the salary can be regenerated cleanly.
     */
    public function destroyMonthLine(Request $request, string $month, SalarySheetLine $line): JsonResponse
    {
        abort_unless($request->user()->isSuperAdmin(), 403, 'Only Super Admin can delete generated approved salaries.');

        $user = $request->user();
        $name = (string) ($line->employee?->full_name ?: 'Employee');
        $this->monthly->deleteApprovedMonthLine($user, $this->companyId(), $month, $line);

        $departmentId = $request->filled('department_id') ? (int) $request->input('department_id') : null;
        $employeeId = $request->filled('employee_id') ? (int) $request->input('employee_id') : null;
        $period = $this->monthly->parseMonth($month);
        $lines = $this->monthly->monthLines($user, $this->companyId(), $month, $departmentId, $employeeId);

        $modalHtml = view('operations.salary-sheets._month-records', [
            'month' => $month,
            'period' => $period,
            'lines' => $lines,
            'summary' => $this->monthly->summarizeLines($lines),
            'isSuperAdmin' => true,
        ])->render();

        $months = $this->monthly->summaryRows(
            $user,
            $this->companyId(),
            trim((string) $request->input('q', '')),
        );
        $monthlyHtml = view('operations.salary-sheets._monthly', [
            'months' => $months,
            'isSuperAdmin' => true,
        ])->render();

        return response()->json([
            'message' => 'Removed generated salary for '.$name.'. Advance balances were restored so you can regenerate.',
            'modal_html' => $modalHtml,
            'monthly_html' => $monthlyHtml,
            'options' => $this->monthly->monthFilterOptions($user, $this->companyId(), $month, $departmentId),
        ]);
    }

    private function downloadMonthExport(Request $request, string $month, string $format): StreamedResponse|RedirectResponse
    {
        $this->authorizeAny('salary.view', 'salary.decide', 'salary.manage');
        $this->guardCompanyExport($request);

        try {
            return $this->monthly->exportMonth($request->user(), $this->companyId(), $month, $format);
        } catch (\RuntimeException $exception) {
            return back()->withErrors(['month' => $exception->getMessage()]);
        }
    }

    /**
     * Validate bulk selection fields, date boundaries, department scope, salary figures, and approved date overlaps.
     *
     * @return array{
     *     data: array<string, mixed>,
     *     start: Carbon,
     *     end: Carbon,
     *     deptScope: array<string, mixed>,
     *     companyId: int,
     *     allowed: list<int>,
     *     piecePay: array<int, array{amount: float}>,
     *     advanceOverrides: array<int, float>,
     *     rentAmounts: array<int, float>
     * }
     */
    private function validateBulkSelection(Request $request, bool $confirming): array
    {
        $data = $request->validate([
            'starts_on' => ['required', 'date'],
            'ends_on' => ['required', 'date', 'after_or_equal:starts_on'],
            'department_id' => ['nullable'],
            'department_ids' => ['nullable'],
            'employee_ids' => ['required', 'array', 'min:1'],
            'employee_ids.*' => ['integer'],
            'piece_amounts' => ['nullable', 'array'],
            'piece_amounts.*' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'advance_deductions' => ['nullable', 'array'],
            'advance_deductions.*' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'rent_amounts' => ['nullable', 'array'],
            'rent_amounts.*' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'overlap_ok' => ['nullable', 'boolean'],
            'review_ok' => ['nullable', 'boolean'],
        ]);

        $start = Carbon::parse($data['starts_on'])->startOfDay();
        $end = Carbon::parse($data['ends_on'])->startOfDay();
        if ($end->gt($start->copy()->addDays(30))) {
            throw ValidationException::withMessages([
                'ends_on' => 'Choose 31 days or fewer. One sheet covers one month.',
            ]);
        }
        if ($confirming && $end->gt(now()->startOfDay())) {
            throw ValidationException::withMessages([
                'ends_on' => 'Future dates cannot be confirmed. Choose dates up to today ('.now()->format('d M Y').').',
            ]);
        }

        $visibleDepartments = $this->salaryDropdownDepartments($request->user());
        $deptScope = $this->resolveDepartmentScope($request, $visibleDepartments, false);
        if (($deptScope['not_available'] ?? false)) {
            throw ValidationException::withMessages([
                'department_ids' => 'Not available — you do not have access to this department.',
            ]);
        }
        if ($deptScope['ids'] === []) {
            throw ValidationException::withMessages([
                'department_ids' => 'Choose one, multiple, or All Departments.',
            ]);
        }

        $people = $this->salaryActiveEmployees($request->user())
            ->whereIn('department_id', $deptScope['ids'])
            ->whereIn('id', $data['employee_ids'])
            ->with(['currentSalary', 'employmentStatus', 'latestExit'])
            ->reorder('employees.employee_code')
            ->get(['employees.id', 'employees.department_id', 'employees.employee_code', 'employees.first_name', 'employees.middle_name', 'employees.last_name', 'employees.salary_type', 'employees.employment_status_id']);

        if ($people->isEmpty()) {
            throw ValidationException::withMessages([
                'employee_ids' => 'Choose at least one person in the selected department(s).',
            ]);
        }

        $unsetPeople = $people->reject(fn ($person) => $person->isHoursSalary() || $person->isPieceSalary())->values();
        if ($unsetPeople->isNotEmpty()) {
            $names = $unsetPeople->map(fn ($person) => $person->full_name.' ('.$person->employee_code.')')->implode(', ');
            throw ValidationException::withMessages([
                'employee_ids' => $names.' need a salary type on the employee profile.',
            ]);
        }

        $rentPartitions = app(\App\Services\Operations\EmployeeRentService::class)->partitionForEmployees($people, $end, replacingFrom: $confirming ? $start : null);
        $rentInputs = array_filter($data['rent_amounts'] ?? [], fn ($value) => $value !== null && $value !== '');
        $rentAmounts = [];
        foreach ($people as $person) {
            $id = (int) $person->id;
            $pendingRent = round((float) ($rentPartitions[$id]['total_pending'] ?? 0.0), 2);
            if (array_key_exists($id, $rentInputs)) {
                $rentAmounts[$id] = round(min(max(0.0, (float) $rentInputs[$id]), $pendingRent), 2);
            } else {
                $rentAmounts[$id] = $pendingRent;
            }
        }

        $hoursPeople = $people->filter(fn ($person) => $person->isHoursSalary())->values();
        $piecePeople = $people->filter(fn ($person) => $person->isPieceSalary())->values();

        $errors = [];
        $fieldErrors = [];
        foreach ($hoursPeople as $person) {
            $id = (int) $person->id;
            if ((float) ($person->currentSalary?->gross_monthly ?? 0) <= 0 && ($rentAmounts[$id] ?? 0.0) <= 0) {
                $errors[] = $person->full_name.' ('.$person->employee_code.') needs a monthly salary amount on Hours & pay before confirming.';
            }
        }

        $savedDrafts = SalarySheetDraft::query()
            ->where('company_id', $this->companyId())
            ->whereDate('starts_on', $start->toDateString())
            ->whereDate('ends_on', $end->toDateString())
            ->whereIn('employee_id', $people->pluck('id')->all())
            ->get()
            ->keyBy('employee_id');

        $pieceAmounts = $data['piece_amounts'] ?? [];
        $piecePay = [];
        $missingPiece = [];
        foreach ($piecePeople as $person) {
            $id = (int) $person->id;
            $rawPiece = $pieceAmounts[$id] ?? ($savedDrafts->get($id)?->piece_amount);
            $hasExplicitZeroWithRent = $rawPiece !== null && $rawPiece !== '' && round((float) $rawPiece, 2) == 0.0 && ($rentAmounts[$id] ?? 0.0) > 0;
            $amount = $rawPiece !== null && $rawPiece !== '' ? round((float) $rawPiece, 2) : 0.0;
            if ($amount <= 0 && ! $hasExplicitZeroWithRent) {
                $missingPiece[] = $person->full_name.' ('.$person->employee_code.')';
                $fieldErrors['piece_amounts.'.$id] = 'Please add salary first.';
                continue;
            }
            $piecePay[$id] = ['amount' => $amount];
        }
        if ($missingPiece !== []) {
            $errors[] = 'Please add salary first for selected piece-based employee(s): '.implode(', ', $missingPiece).'.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages(array_merge(['employee_ids' => implode(' ', $errors)], $fieldErrors));
        }

        $companyId = (int) ($deptScope['departments']->first()?->company_id ?? $this->companyId());
        $allowed = $people->pluck('id')->map(fn ($id) => (int) $id)->all();

        $approvedOverlaps = $this->monthly->approvedOverlapsForEmployees($companyId, $allowed, $start, $end);
        if ($approvedOverlaps !== []) {
            $byId = $people->keyBy('id');
            $details = [];
            foreach ($approvedOverlaps as $empId => $info) {
                $person = $byId->get((int) $empId);
                $label = $person ? ($person->full_name.' ('.$person->employee_code.')') : ('Employee #'.$empId);
                $nextDay = Carbon::parse($info['ends_on'])->addDay()->format('d M Y');
                $details[] = $label.' already approved for '.$info['label'].' (select dates from '.$nextDay.' onwards)';
                if (count($details) >= 3) {
                    $remaining = count($approvedOverlaps) - 3;
                    if ($remaining > 0) {
                        $details[] = 'and '.$remaining.' more';
                    }
                    break;
                }
            }

            throw ValidationException::withMessages([
                'overlap' => 'Already approved salary exists on selected dates: '.implode('; ', $details).'. Change the date range for unpaid days only or uncheck already-approved employees.',
            ]);
        }

        $advanceOverrides = [];
        $advInputs = $data['advance_deductions'] ?? [];
        $draftMissingInputIds = $people
            ->map(fn ($person) => (int) $person->id)
            ->filter(fn (int $empId) => ! array_key_exists($empId, $advInputs) && $savedDrafts->get($empId)?->advance_deduction !== null)
            ->values()
            ->all();
        $activeByEmp = $draftMissingInputIds !== []
            ? Advance::query()
                ->whereIn('employee_id', $draftMissingInputIds)
                ->where('status', 'active')
                ->where('balance', '>', 0)
                ->get(['id', 'employee_id', 'amount', 'balance', 'status', 'decided_at', 'created_at'])
                ->groupBy('employee_id')
            : collect();
        foreach ($people as $person) {
            $empId = (int) $person->id;
            if (array_key_exists($empId, $advInputs) && $advInputs[$empId] !== null && $advInputs[$empId] !== '') {
                $advanceOverrides[$empId] = round((float) $advInputs[$empId], 2);
            } elseif ($savedDrafts->get($empId)?->advance_deduction !== null) {
                $empDraft = $savedDrafts->get($empId);
                $empAdvs = $activeByEmp->get($empId) ?? collect();
                $empTotalPending = round((float) $empAdvs->sum('balance'), 2);
                $advanceOverrides[$empId] = \App\Support\PayrollMath::resolveDraftDeduction(
                    $empAdvs,
                    (float) $empDraft->advance_deduction,
                    $empDraft->edited_at,
                    $empTotalPending,
                    $empTotalPending,
                );
            }
        }

        return [
            'data' => $data,
            'start' => $start,
            'end' => $end,
            'deptScope' => $deptScope,
            'companyId' => $companyId,
            'allowed' => $allowed,
            'piecePay' => $piecePay,
            'advanceOverrides' => $advanceOverrides,
            // Automatic rent is allocated under the transaction after releasing pending plans.
            'rentAmounts' => array_intersect_key($rentAmounts, $rentInputs),
        ];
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
        DB::transaction(function () use ($salarySheet, $request): void {
            $locked = SalarySheet::query()->whereKey($salarySheet->id)->lockForUpdate()->first();
            if (! $locked) {
                return;
            }
            $this->recoveries->reverseSheet($locked, $request->user()->id);
            app(\App\Services\Operations\EmployeeRentService::class)->reverseSheet($locked);
            $locked->lines()->delete();
            $locked->delete();
        });

        $message = 'Salary request “'.$title.'” deleted.';
        if ($request->ajax() || $request->expectsJson()) {
            return response()->json(['message' => $message]);
        }

        return redirect()->to($this->resolveSalaryReturnUrl($request))->with('status', $message);
    }

    public function show(Request $request, SalarySheet $salarySheet): View
    {
        $this->authorizeAny('salary.view', 'salary.draft', 'salary.decide', 'salary.manage');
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
            abort_unless($salarySheet->status === 'approved', 404);
            $ownId = PayAccess::ownEmployeeId($user);
            abort_unless($ownId, 403);
            $salarySheet->setRelation(
                'lines',
                $salarySheet->lines->where('employee_id', $ownId)->values(),
            );
            abort_if($salarySheet->lines->isEmpty(), 404);
        } elseif (! PayAccess::canSeeAllSalaryDepartments($user)) {
            $allowedIds = PayAccess::allowedSalaryEmployeeIds($user, (int) $salarySheet->company_id) ?? [];
            $salarySheet->setRelation(
                'lines',
                $salarySheet->lines->whereIn('employee_id', $allowedIds)->values(),
            );
            abort_if($salarySheet->lines->isEmpty(), 404);
        }

        $canBank = $user->hasPermission('bank.view')
            || $user->hasPermission('bank_accounts.view')
            || $user->hasPermission('bank_accounts.manage')
            || $user->hasPermission('payments.release');
        $lineEmpIds = $salarySheet->lines->pluck('employee_id');
        $advanceHistories = $this->recoveries->historiesForEmployees($lineEmpIds);
        $draftEventsByEmployee = SalarySheetDraftEvent::query()
            ->where('company_id', $salarySheet->company_id)
            ->whereDate('starts_on', $salarySheet->starts_on->toDateString())
            ->whereDate('ends_on', $salarySheet->ends_on->toDateString())
            ->whereIn('employee_id', $lineEmpIds->all() ?: [0])
            ->with('editor.employee')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->groupBy('employee_id');

        $returnTo = $this->resolveSalaryReturnUrl($request);
        if ($returnTo !== $this->salarySheetsIndexPath()) {
            $request->session()->put($this->salaryReturnSessionKey(), $returnTo);
        }

        return view('operations.salary-sheets.show', [
            'sheet' => $salarySheet,
            'returnTo' => $returnTo,
            'advanceHistories' => $advanceHistories,
            'draftEventsByEmployee' => $draftEventsByEmployee,
            'canViewAdvanceRecords' => $user->hasAnyPermission(['advances.view', 'advances.manage', 'advances.decide', 'salary.manage', 'salary.draft']),
            'canDecide' => ! $selfOnly && $user->hasPermission('salary.decide'),
            'canAdjustNet' => ! $selfOnly && $user->hasPermission('salary.manage'),
            'canEditAdvance' => ! $selfOnly && $user->hasAnyPermission(['salary.draft', 'salary.manage', 'salary.decide', 'advances.manage']),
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
        $this->authorizeAny('salary.view', 'salary.draft', 'salary.decide', 'salary.manage');
        $this->guard($request, $salarySheet);
        $this->guardCompanyExport($request);

        return $this->exporter->excel($salarySheet);
    }

    public function payoutExcel(Request $request, SalarySheet $salarySheet): StreamedResponse
    {
        $this->authorizeAny('salary.view', 'salary.draft', 'salary.decide', 'salary.manage');
        $this->guard($request, $salarySheet);
        $this->guardCompanyExport($request);
        abort_unless($salarySheet->status === 'approved', 422, 'Bank payout Excel is available only after the salary sheet is approved.');

        return $this->exporter->payoutExcel($salarySheet);
    }

    public function pdf(Request $request, SalarySheet $salarySheet)
    {
        $this->authorizeAny('salary.view', 'salary.draft', 'salary.decide', 'salary.manage');
        $this->guard($request, $salarySheet);
        $this->guardCompanyExport($request);

        return $this->exporter->pdf($salarySheet);
    }

    public function lineExcel(Request $request, SalarySheet $salarySheet, SalarySheetLine $line)
    {
        $this->authorizeAny('salary.view', 'salary.draft', 'salary.decide', 'salary.manage');
        $this->guard($request, $salarySheet);
        $this->guardCompanyExport($request);
        abort_unless((int) $line->salary_sheet_id === (int) $salarySheet->id, 404);
        $this->guardOwnLine($request, $line);

        return $this->exporter->excelPerson($salarySheet, $line);
    }

    public function linePdf(Request $request, SalarySheet $salarySheet, SalarySheetLine $line)
    {
        $this->authorizeAny('salary.view', 'salary.draft', 'salary.decide', 'salary.manage');
        $this->guard($request, $salarySheet);
        abort_unless((int) $line->salary_sheet_id === (int) $salarySheet->id, 404);
        if (PayAccess::selfSalary($request->user())) {
            abort_unless($salarySheet->status === 'approved', 404);
        }
        $this->guardOwnLine($request, $line);

        return $this->exporter->pdfPerson($salarySheet, $line);
    }

    public function pieceTemplate(Request $request): StreamedResponse
    {
        $this->authorizeAny('salary.draft', 'salary.manage', 'salary.decide');
        $user = $request->user();
        $visibleDepartments = $this->salaryDropdownDepartments($user);
        $hasExplicitInput = $request->has('department_ids') || $request->has('department_id') || $request->boolean('depts_empty');
        $deptScope = $this->resolveDepartmentScope($request, $visibleDepartments, false);
        abort_if($deptScope['not_available'] ?? false, 403);

        $deptIds = $deptScope['ids'];
        if (! $hasExplicitInput && $deptIds === []) {
            $deptIds = PayAccess::canSeeAllSalaryDepartments($user)
                ? $visibleDepartments->pluck('id')->map(fn ($id) => (int) $id)->values()->all()
                : $this->salaryActiveEmployees($user)
                    ->pluck('department_id')
                    ->filter()
                    ->unique()
                    ->map(fn ($id) => (int) $id)
                    ->values()
                    ->all();
        }

        $people = $deptIds === []
            ? collect()
            : $this->salaryActiveEmployees($user)
                ->where('employees.salary_type', Employee::SALARY_PIECE)
                ->whereIn('employees.department_id', $deptIds)
                ->with('department:id,name')
                ->reorder('employees.department_id')
                ->orderBy('employees.employee_code')
                ->get([
                    'employees.id',
                    'employees.employee_code',
                    'employees.first_name',
                    'employees.middle_name',
                    'employees.last_name',
                    'employees.department_id',
                    'employees.salary_type',
                ]);

        $book = new Spreadsheet;
        $book->getDefaultStyle()->getFont()->setName('Calibri')->setSize(10);
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Piece Salary Sample');

        $headers = ['Employee ID', 'Name', 'Department', 'Net Salary'];
        foreach ($headers as $idx => $heading) {
            $col = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($idx + 1);
            $sheet->setCellValue($col.'1', $heading);
        }
        $sheet->getStyle('A1:D1')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1E293B']],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(24);
        $sheet->freezePane('A2');

        $rowNum = 2;
        foreach ($people as $person) {
            $sheet->setCellValueExplicit('A'.$rowNum, (string) $person->employee_code, DataType::TYPE_STRING);
            $sheet->setCellValue('B'.$rowNum, (string) $person->full_name);
            $sheet->setCellValue('C'.$rowNum, (string) ($person->department?->name ?? '—'));
            $sheet->setCellValue('D'.$rowNum, '');
            $rowNum++;
        }

        $lastDataRow = max(2, $rowNum - 1);
        $sheet->getStyle("A1:D{$lastDataRow}")->getBorders()->getAllBorders()->applyFromArray([
            'borderStyle' => Border::BORDER_THIN,
            'color' => ['rgb' => 'CBD5E1'],
        ]);
        $sheet->getStyle("D2:D{$lastDataRow}")->getNumberFormat()->setFormatCode('#,##0.00');
        $sheet->getStyle("D2:D{$lastDataRow}")->getFill()->applyFromArray([
            'fillType' => Fill::FILL_SOLID,
            'startColor' => ['rgb' => 'FEFCE8'],
        ]);

        foreach (['A' => 18, 'B' => 30, 'C' => 22, 'D' => 16] as $col => $width) {
            $sheet->getColumnDimension($col)->setWidth($width);
        }

        return response()->streamDownload(function () use ($book): void {
            (new Xlsx($book))->save('php://output');
        }, 'piece-salary-sample.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function pieceImport(Request $request): JsonResponse
    {
        $this->authorizeAny('salary.draft', 'salary.manage', 'salary.decide');
        abort_if(PayAccess::selfSalary($request->user()), 403);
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

        $visibleDepartments = $this->salaryDropdownDepartments($request->user());
        $deptScope = $this->resolveDepartmentScope($request, $visibleDepartments, false);
        if ($deptScope['not_available'] ?? false) {
            return response()->json(['message' => 'Not available — you do not have access to this department.'], 403);
        }
        abort_if($deptScope['ids'] === [], 404);

        try {
            $rows = $this->pieceImport->rows($request->file('file'));
        } catch (\Throwable) {
            return response()->json(['message' => 'Could not read this Excel file.'], 422);
        }

        if ($rows === []) {
            return response()->json(['message' => 'The file has no employee rows.'], 422);
        }

        $visible = $this->salaryActiveEmployees($request->user())
            ->get(['id', 'employee_code', 'department_id', 'salary_type']);
        $companyPeople = $visible->keyBy(fn (Employee $person) => strtoupper((string) $person->employee_code));
        $people = $visible->whereIn('department_id', $deptScope['ids']);
        $byCode = $people->keyBy(fn (Employee $person) => strtoupper((string) $person->employee_code));
        $byId = $people->keyBy('id');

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

            if ($row['amount'] > 99999999.99) {
                $skipped[] = ['code' => $row['code'], 'reason' => 'Salary exceeds the allowed amount.'];
                continue;
            }
            $person = $byCode->get($code);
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

            if (isset($applied[(int) $person->id])) {
                $skipped[] = ['code' => $person->employee_code, 'reason' => 'Duplicate employee. The last valid amount was saved.'];
            }
            $applied[(int) $person->id] = [
                'id' => (int) $person->id,
                'code' => (string) $person->employee_code,
                'amount' => $row['amount'],
            ];
        }

        $approved = $this->monthly->approvedOverlapsForEmployees($this->companyId(), array_keys($applied), $start, $end);
        foreach ($approved as $id => $overlap) {
            $skipped[] = ['code' => $applied[$id]['code'], 'reason' => 'Already approved for these dates.'];
            unset($applied[$id]);
        }
        if ($applied !== []) {
            $changes = collect($applied)->map(fn (array $item) => [
                'piece_amount' => $item['amount'],
                'note' => 'Imported piece salary',
            ]);
            $saved = $this->persistSalaryDrafts($request->user(), $start, $end, $changes, $deptScope['ids']);
            foreach ($saved as $id => $draft) {
                $applied[$id]['piece_amount'] = $draft['piece_amount'];
                $applied[$id]['advance_deduction'] = $draft['advance_deduction'];
                $applied[$id]['editor'] = $draft['editor'];
                $applied[$id]['events'] = $draft['events'];
            }
        }
        $applied = array_values($applied);
        $message = count($applied).' piece '.(count($applied) === 1 ? 'salary' : 'salaries').' saved for '.$start->format('d M Y').' – '.$end->format('d M Y').'.';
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

    public function adjustRent(Request $request, SalarySheet $salarySheet, SalarySheetLine $line): JsonResponse
    {
        $this->authorizeAny('salary.manage');
        $this->guard($request, $salarySheet);
        abort_unless((int) $line->salary_sheet_id === (int) $salarySheet->id, 404);
        if (! $salarySheet->isPending()) {
            return response()->json(['message' => 'This salary request is already decided.'], 422);
        }

        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0', 'max:99999999.99'],
        ]);

        try {
            $updatedLine = app(\App\Services\Operations\EmployeeRentService::class)->changeLineRent(
                $salarySheet,
                $line,
                (float) $data['amount'],
            );
        } catch (ValidationException $exception) {
            return response()->json([
                'message' => collect($exception->errors())->flatten()->first(),
                'errors' => $exception->errors(),
            ], 422);
        }

        $line = $updatedLine->fresh(['employee.department', 'employee.employeeType']);
        $sheet = $salarySheet->fresh(['lines']);
        $dates = [];
        $cursor = $sheet->starts_on->copy();
        while ($cursor->lte($sheet->ends_on)) {
            $dates[] = $cursor->toDateString();
            $cursor->addDay();
        }
        $user = $request->user();
        $advanceHistories = $this->recoveries->historiesForEmployees(collect([(int) $line->employee_id]));
        $html = view('operations.salary-sheets._line', [
            'sheet' => $sheet,
            'line' => $line,
            'dates' => $dates,
            'advanceHistory' => $advanceHistories[(int) $line->employee_id] ?? [],
            'canViewAdvanceRecords' => $user->hasAnyPermission(['advances.view', 'advances.manage', 'advances.decide', 'salary.manage', 'salary.draft']),
            'canAdjustNet' => $user->hasPermission('salary.manage'),
            'canEditAdvance' => $user->hasAnyPermission(['salary.draft', 'salary.manage', 'salary.decide', 'advances.manage']),
            'canEditPunch' => $user->hasPermission('attendance.edit'),
        ])->render();

        return response()->json([
            'message' => 'Monthly rent updated for '.$line->employee?->full_name.'.',
            'line_id' => $line->id,
            'html' => $html,
            'totals' => [
                'earned' => round((float) $sheet->lines->sum('earned'), 2),
                'rent' => round((float) $sheet->lines->sum('rent'), 2),
                'advance' => round((float) $sheet->lines->sum('advance'), 2),
                'deductions' => round((float) $sheet->lines->sum('deductions'), 2),
                'net' => round((float) $sheet->lines->sum('net'), 2),
            ],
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
        $advanceHistories = $this->recoveries->historiesForEmployees(collect([(int) $line->employee_id]));
        $html = view('operations.salary-sheets._line', [
            'sheet' => $sheet,
            'line' => $line,
            'dates' => $dates,
            'advanceHistory' => $advanceHistories[(int) $line->employee_id] ?? [],
            'canViewAdvanceRecords' => $user->hasAnyPermission(['advances.view', 'advances.manage', 'advances.decide', 'salary.manage']),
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

        $alreadyDecided = false;
        $reviewMessage = null;

        DB::transaction(function () use ($sheet, $status, $request, $reason, &$alreadyDecided, &$reviewMessage): void {
            $locked = SalarySheet::query()->whereKey($sheet->id)->lockForUpdate()->firstOrFail();
            if (! $locked->isPending()) {
                $alreadyDecided = true;

                return;
            }

            if ($status === 'approved' && ! $request->boolean('review_ok')) {
                $locked->loadMissing('lines.employee');
                $review = $locked->lines->filter(fn (SalarySheetLine $line) => (float) $line->net < 0);
                if ($review->isNotEmpty()) {
                    $names = $review->map(fn (SalarySheetLine $line) => $line->employee?->full_name ?: 'Employee')->implode(', ');
                    $reviewMessage = 'Advance deduction exceeds payable salary for '.$names.'. Review the recovery amount before approving payroll.';

                    return;
                }
            }

            $locked->update([
                'status' => $status,
                'decided_by' => $request->user()->id,
                'decided_at' => now(),
                'decision_note' => $reason,
            ]);
            if ($status === 'approved') {
                $this->builder->settleAdvances($locked, $request->user()->id);
                $locked->loadMissing('lines:id,salary_sheet_id,employee_id');
                foreach ($locked->lines->pluck('employee_id')->unique() as $empId) {
                    $this->recoveries->replanEmployee((int) $empId, $request->user()->id);
                }
            } else {
                $this->recoveries->cancelSheet($locked, $request->user()->id);
                app(\App\Services\Operations\EmployeeRentService::class)->cancelSheet($locked);
            }
        });

        if ($alreadyDecided) {
            $message = 'This salary request is already decided.';
            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 422);
            }

            return back()->withErrors(['status' => $message]);
        }

        if ($reviewMessage !== null) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $reviewMessage, 'review' => true], 422);
            }

            return back()->withErrors(['status' => $reviewMessage]);
        }

        $sheet = $sheet->fresh(['author', 'decider']);
        $this->notify($sheet, $status, $request->user()->id);

        $message = $status === 'approved'
            ? 'Salary approved.'
            : 'Salary rejected.';

        if ($request->expectsJson()) {
            $sheet->load(['lines.employee.department', 'lines.employee.employeeType']);
            $user = $request->user();
            $selfOnly = PayAccess::selfSalary($user);
            $dates = [];
            $cursor = $sheet->starts_on->copy();
            while ($cursor->lte($sheet->ends_on)) {
                $dates[] = $cursor->toDateString();
                $cursor->addDay();
            }
            $advanceHistories = $this->recoveries->historiesForEmployees($sheet->lines->pluck('employee_id'));
            $linesHtml = $sheet->lines->map(fn (SalarySheetLine $line): string => view('operations.salary-sheets._line', [
                'sheet' => $sheet,
                'line' => $line,
                'dates' => $dates,
                'advanceHistory' => $advanceHistories[(int) $line->employee_id] ?? [],
                'canViewAdvanceRecords' => $user->hasAnyPermission(['advances.view', 'advances.manage', 'advances.decide', 'salary.manage']),
                'canAdjustNet' => ! $selfOnly && $user->hasPermission('salary.manage'),
                'canEditAdvance' => ! $selfOnly && ($user->hasPermission('salary.manage') || $user->hasPermission('advances.manage')),
                'canEditPunch' => false,
                'canExportLine' => ! $selfOnly,
            ])->render())->implode('');

            return response()->json([
                'message' => $message,
                'status' => $sheet->status,
                'payout_url' => $status === 'approved' ? route('salary-sheets.payout-excel', $sheet) : null,
                'bank_url' => $status === 'approved' ? route('bank.index', ['salary_sheet_id' => $sheet->id]) : null,
                'decision' => view('operations.salary-sheets._decision', [
                    'sheet' => $sheet,
                    'canDecide' => true,
                ])->render(),
                'lines_html' => $linesHtml,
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

        if ($event === 'approved') {
            $empIds = $sheet->lines()->pluck('employee_id');
            if ($empIds->isNotEmpty()) {
                Employee::query()
                    ->whereIn('id', $empIds)
                    ->whereNotNull('user_id')
                    ->with('user')
                    ->get()
                    ->each(function (Employee $emp) use ($recipients, $exceptUserId): void {
                        if ($emp->user && $emp->user->is_active && (int) $emp->user->id !== (int) $exceptUserId) {
                            $recipients->push($emp->user);
                        }
                    });
            }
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

        $selfOnly = PayAccess::selfSalary($request->user());
        if ($selfOnly) {
            $ownId = PayAccess::ownEmployeeId($request->user()) ?: 0;
            $query->where('status', 'approved')
                ->whereHas('lines', fn ($lines) => $lines->where('employee_id', $ownId))
                ->with(['lines' => fn ($lines) => $lines->where('employee_id', $ownId)])
                ->withCount(['lines as lines_count' => fn ($lines) => $lines->where('employee_id', $ownId)])
                ->withSum(['lines as lines_sum_net' => fn ($lines) => $lines->where('employee_id', $ownId)], 'net');
        }

        if ($search = trim((string) $request->input('q', ''))) {
            $query->where(function ($inner) use ($search) {
                $inner->where('title', 'like', '%'.$search.'%')
                    ->orWhere('starts_on', 'like', '%'.$search.'%')
                    ->orWhere('ends_on', 'like', '%'.$search.'%')
                    ->orWhereHas('lines.employee', fn ($people) => $people->search($search));
            });
        }
        $status = (string) $request->input('status', '');
        if (! $selfOnly && in_array($status, ['pending', 'approved', 'rejected'], true)) {
            $query->where('status', $status);
        }

        return ($selfOnly ? $query->latest('ends_on')->latest('id') : $query->latest('id'))
            ->paginate(\App\Support\PageSize::resolve($request, 12))
            ->withQueryString();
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
     * Subordinate parent logins see all active company departments in the dropdown, while non-accessible
     * selections yield `not_available = true` so `#sgPeople` displays "Not available".
     *
     * @param  \Illuminate\Support\Collection<int, Department>  $visible
     * @return array{ids: list<int>, all: bool, raw: list<string>, departments: \Illuminate\Support\Collection<int, Department>, label: string, single: ?Department, not_available: bool}
     */
    private function resolveDepartmentScope(Request $request, \Illuminate\Support\Collection $visible, bool $defaultIfEmpty): array
    {
        if ($visible->isEmpty()) {
            return ['ids' => [], 'all' => false, 'raw' => [], 'departments' => collect(), 'label' => '', 'single' => null, 'not_available' => false];
        }

        $user = $request->user();
        $seeAll = PayAccess::canSeeAllSalaryDepartments($user);
        $accessibleDeptIds = $seeAll
            ? $visible->pluck('id')->map(fn ($id) => (int) $id)->values()->all()
            : $this->salaryActiveEmployees($user)
                ->pluck('department_id')
                ->filter()
                ->unique()
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();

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
            $allowedDepts = $visible->whereIn('id', $accessibleDeptIds)->values();
            if ($allowedDepts->isEmpty()) {
                return ['ids' => [], 'all' => true, 'raw' => ['all'], 'departments' => collect(), 'label' => 'All Departments', 'single' => null, 'not_available' => true];
            }

            $label = $allowedDepts->count() === 1 ? $allowedDepts->first()->name : 'All Departments';

            return [
                'ids' => $allowedDepts->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
                'all' => true,
                'raw' => ['all'],
                'departments' => $allowedDepts,
                'label' => $label,
                'single' => $allowedDepts->count() === 1 ? $allowedDepts->first() : null,
                'not_available' => false,
            ];
        }

        $byId = $visible->keyBy(fn (Department $department) => (string) $department->id);
        $picked = $tokens->map(fn (string $token) => $byId->get($token))->filter()->values();

        if ($picked->isEmpty() && $defaultIfEmpty) {
            $allowedPool = $seeAll ? $visible : $visible->whereIn('id', $accessibleDeptIds)->values();
            $default = $allowedPool->firstWhere('code', 'SEAT') ?? $allowedPool->first();
            $picked = $default ? collect([$default]) : collect();
        }

        if ($picked->isEmpty()) {
            return ['ids' => [], 'all' => false, 'raw' => [], 'departments' => collect(), 'label' => '', 'single' => null, 'not_available' => false];
        }

        if (! $seeAll) {
            $pickedIds = $picked->pluck('id')->map(fn ($id) => (int) $id)->all();
            $allowedPicked = $picked->whereIn('id', $accessibleDeptIds)->values();
            if ($allowedPicked->isEmpty()) {
                return [
                    'ids' => [],
                    'all' => false,
                    'raw' => array_map(fn (int $id) => (string) $id, $pickedIds),
                    'departments' => collect(),
                    'label' => $picked->pluck('name')->implode(', '),
                    'single' => null,
                    'not_available' => true,
                ];
            }
            $picked = $allowedPicked;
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
            'not_available' => false,
        ];
    }

    /**
     * Departments shown in the Salary Sheets department selector.
     * Owners, HR, Head, Accounts, and Parent Managers see all active company departments (with `All Departments`);
     * scoped Payroll Admins keep their strict UserScope departments.
     *
     * @return \Illuminate\Support\Collection<int, Department>
     */
    private function salaryDropdownDepartments(User $user): \Illuminate\Support\Collection
    {
        if ($user->hasRole('payroll-admin') && $user->scopes()->exists()) {
            return Department::query()->visibleTo($user)->where('is_active', true)->orderBy('name')->get(['id', 'company_id', 'name', 'code']);
        }

        return Department::query()
            ->where('company_id', $this->companyId())
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'company_id', 'name', 'code']);
    }

    /**
     * Active non-blocked employees visible to the current user for Salary Sheets.
     */
    private function salaryActiveEmployees(User $user): \Illuminate\Database\Eloquent\Builder
    {
        $query = Employee::query()
            ->where('company_id', $this->companyId())
            ->where('is_blocked', false)
            ->whereHas('employmentStatus', fn ($q) => $q->where('is_exit', false)->where('is_active', true))
            ->where(function ($q): void {
                $q->whereNull('user_id')
                    ->orWhereHas('user', fn ($u) => $u->where('is_active', true));
            });

        if (! PayAccess::canSeeAllSalaryDepartments($user)) {
            $query->visibleTo($user);
        }

        return $query->orderBy('first_name');
    }

    /**
     * @param  list<int>  $departmentIds
     * @return array{
     *     people: \Illuminate\Support\Collection<int, Employee>,
     *     hours_total: float,
     *     piece_total: float,
     *     hours_count: int,
     *     piece_count: int
     * }
     */
    private function peopleFor(Request $request, array $departmentIds, ?Carbon $start = null, ?Carbon $end = null): array
    {
        if ($departmentIds === []) {
            return ['people' => collect(), 'hours_total' => 0.0, 'piece_total' => 0.0, 'hours_count' => 0, 'piece_count' => 0];
        }

        $people = $this->salaryActiveEmployees($request->user())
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

        return $this->preview->enrich($people, $start, $end);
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
        $user = $request->user();
        abort_unless($user->hasAnyPermission(['salary.draft', 'salary.manage', 'salary.decide', 'advances.manage']), 403);
        $this->guard($request, $salarySheet);
        abort_unless((int) $line->salary_sheet_id === (int) $salarySheet->id, 404);
        abort_unless(
            $this->salaryActiveEmployees($user)->whereKey($line->employee_id)->exists(),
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
        $advanceHistories = $this->recoveries->historiesForEmployees(collect([(int) $line->employee_id]));
        $html = view('operations.salary-sheets._line', [
            'sheet' => $sheet,
            'line' => $line,
            'dates' => $dates,
            'advanceHistory' => $advanceHistories[(int) $line->employee_id] ?? [],
            'canViewAdvanceRecords' => $user->hasAnyPermission(['advances.view', 'advances.manage', 'advances.decide', 'salary.manage', 'salary.draft']),
            'canAdjustNet' => $user->hasPermission('salary.manage'),
            'canEditAdvance' => $user->hasAnyPermission(['salary.draft', 'salary.manage', 'salary.decide', 'advances.manage']),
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

    private function salarySheetsIndexPath(): string
    {
        return route('salary-sheets.index', [], false);
    }

    private function salaryReturnSessionKey(): string
    {
        return 'salary_sheets.return_to.company_'.$this->companyId();
    }

    private function sanitizeSalaryReturnUrl(mixed $candidate, Request $request): ?string
    {
        if (! is_scalar($candidate)) {
            return null;
        }
        $raw = trim((string) $candidate);
        if ($raw === '' || preg_match('/[\r\n\0]/', $raw)) {
            return null;
        }

        $parsed = parse_url($raw);
        if (! is_array($parsed)) {
            return null;
        }
        if (isset($parsed['host']) && strcasecmp((string) $parsed['host'], $request->getHost()) !== 0) {
            return null;
        }

        $indexPath = $this->salarySheetsIndexPath();
        $path = '/'.ltrim((string) ($parsed['path'] ?? ''), '/');
        if ($path !== $indexPath) {
            return null;
        }

        $query = [];
        if (! empty($parsed['query'])) {
            parse_str((string) $parsed['query'], $query);
        }

        $clean = $this->cleanSalaryQueryParams($query);
        $qs = http_build_query($clean);

        return $qs !== '' ? $indexPath.'?'.$qs : $indexPath;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function cleanSalaryQueryParams(array $query): array
    {
        $ignored = ['partial', '_', 'return_to'];
        $clean = [];
        foreach ($query as $key => $value) {
            if (! is_string($key) || in_array($key, $ignored, true)) {
                continue;
            }
            if (is_array($value)) {
                $list = array_values(array_filter(
                    array_map(fn ($item) => is_scalar($item) ? trim((string) $item) : '', $value),
                    fn (string $item) => $item !== '',
                ));
                if ($list !== []) {
                    $clean[$key] = $list;
                }

                continue;
            }
            if (is_scalar($value)) {
                $str = trim((string) $value);
                if ($str !== '') {
                    $clean[$key] = $str;
                }
            }
        }

        return $clean;
    }

    private function storeSalaryReturnUrl(Request $request): string
    {
        $indexPath = $this->salarySheetsIndexPath();
        $clean = $this->cleanSalaryQueryParams($request->query());
        $qs = http_build_query($clean);
        $url = $qs !== '' ? $indexPath.'?'.$qs : $indexPath;

        if (! $request->ajax() && ! $request->boolean('partial')) {
            $request->session()->put($this->salaryReturnSessionKey(), $url);
        }

        return $url;
    }

    private function resolveSalaryReturnUrl(Request $request): string
    {
        $fromQuery = $this->sanitizeSalaryReturnUrl($request->query('return_to'), $request);
        if ($fromQuery !== null) {
            return $fromQuery;
        }

        $fromReferer = $this->sanitizeSalaryReturnUrl($request->headers->get('referer'), $request);
        if ($fromReferer !== null) {
            return $fromReferer;
        }

        $fromSession = $this->sanitizeSalaryReturnUrl($request->session()->get($this->salaryReturnSessionKey()), $request);
        if ($fromSession !== null) {
            return $fromSession;
        }

        return route('salary-sheets.index');
    }
}
